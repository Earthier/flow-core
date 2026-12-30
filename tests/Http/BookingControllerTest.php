<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Tests\Http;

use BridgeWork\FlowCore\Adapters\Pdo\PdoTransactionManager;
use BridgeWork\FlowCore\Adapters\Sqlite\SqliteAuditWriter;
use BridgeWork\FlowCore\Adapters\Sqlite\SqliteBookingRepository;
use BridgeWork\FlowCore\Adapters\Sqlite\SqliteIdempotencyStore;
use BridgeWork\FlowCore\Adapters\Sqlite\SqliteServiceCatalogRepository;
use BridgeWork\FlowCore\Application\BookingService;
use BridgeWork\FlowCore\Authorization\CapabilityPolicy;
use BridgeWork\FlowCore\Booking\TimeRange;
use BridgeWork\FlowCore\Catalog\ServiceDefinition;
use BridgeWork\FlowCore\Http\BookingController;
use BridgeWork\FlowCore\Http\HttpRequest;
use BridgeWork\FlowCore\Identity\TenantContext;
use BridgeWork\FlowCore\Shared\Money;
use DateTimeImmutable;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class BookingControllerTest extends TestCase
{
    private PDO $db;
    private BookingController $controller;
    private TenantContext $manager;
    private TenantContext $reception;

    protected function setUp(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('PDO SQLite driver is not installed.');
        }

        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->exec('PRAGMA foreign_keys=ON');
        foreach (['001_initial_schema.sql', '005_business_configuration.sql', '006_schedule_blocks.sql'] as $file) {
            $path = dirname(__DIR__, 2) . '/adapters/sqlite/migrations/' . $file;
            $sql = file_get_contents($path);
            if ($sql === false) {
                throw new RuntimeException('Cannot read ' . $file);
            }
            $this->db->exec($sql);
        }
        $this->db->exec("INSERT INTO tenants(id, created_at) VALUES('tenant-a', 1), ('tenant-b', 1)");

        $services = new SqliteServiceCatalogRepository($this->db);
        $services->saveForTenant('tenant-a', new ServiceDefinition('consultation', 'Consultation', 1800, new Money(2500, 'EGP')));
        $transactions = new PdoTransactionManager($this->db);
        $bookings = new BookingService(
            new SqliteBookingRepository($this->db),
            $services,
            new class implements \BridgeWork\FlowCore\Ports\BookingSchedulePolicy {
                public function assertBookable(string $tenantId, ?string $staffId, TimeRange $requestedTime): void
                {
                }
            },
            new SqliteIdempotencyStore($this->db, $transactions),
            new SqliteAuditWriter($this->db),
            new CapabilityPolicy([
                'manager' => ['booking.create', 'booking.transition', 'booking.reschedule'],
                'reception' => ['booking.create'],
            ]),
        );
        $this->controller = new BookingController($bookings, $services);
        $this->manager = new TenantContext('tenant-a', 'manager-a', 'manager');
        $this->reception = new TenantContext('tenant-a', 'reception-a', 'reception');
    }

    public function testCreateIsIdempotentAndReturnsPersistedAppointment(): void
    {
        $payload = [
            'appointment_id' => 'appointment-a',
            'customer_id' => 'customer-a',
            'service_id' => 'consultation',
            'staff_id' => null,
            'starts_at' => '2026-12-30T09:00:00+02:00',
        ];
        $first = $this->request('POST', '/api/v1/bookings', $payload, $this->reception, 'booking:create:a');
        $retry = $this->request('POST', '/api/v1/bookings', $payload, $this->reception, 'booking:create:a');

        self::assertSame(201, $first->status);
        self::assertSame(201, $retry->status);
        self::assertSame('appointment-a', $this->decode($first)['appointment']['id']);
        self::assertSame('pending', $this->decode($retry)['appointment']['status']);
        self::assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM appointments')->fetchColumn());
        self::assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM audit_events')->fetchColumn());
    }

    public function testStatusTransitionAndRescheduleEndpointsUseIdempotencyKeys(): void
    {
        $created = $this->request('POST', '/api/v1/bookings', [
            'appointment_id' => 'appointment-b',
            'customer_id' => 'customer-b',
            'service_id' => 'consultation',
            'starts_at' => '2026-12-30T09:00:00+02:00',
        ], $this->manager, 'booking:create:b');
        self::assertSame(201, $created->status);

        $confirmed = $this->request('PATCH', '/api/v1/bookings/appointment-b/status', [
            'status' => 'confirmed',
        ], $this->manager, 'booking:confirm:b');
        self::assertSame(200, $confirmed->status);
        self::assertSame('confirmed', $this->decode($confirmed)['appointment']['status']);

        $rescheduled = $this->request('PUT', '/api/v1/bookings/appointment-b/reschedule', [
            'starts_at' => '2026-12-30T10:00:00+02:00',
            'ends_at' => '2026-12-30T10:30:00+02:00',
        ], $this->manager, 'booking:reschedule:b');
        self::assertSame(200, $rescheduled->status);
        self::assertSame('2026-12-30T08:00:00+00:00', $this->decode($rescheduled)['appointment']['starts_at']);
        self::assertSame(3, $this->decode($rescheduled)['appointment']['version']);
    }

    public function testMissingServiceIdempotencyAndUnauthorizedCallsAreRejected(): void
    {
        $missingService = $this->request('POST', '/api/v1/bookings', [
            'appointment_id' => 'missing-service',
            'customer_id' => 'customer-a',
            'service_id' => 'unknown',
            'starts_at' => '2026-12-30T09:00:00+02:00',
        ], $this->manager, 'booking:create:missing');
        self::assertSame(404, $missingService->status);

        $missingKey = $this->request('POST', '/api/v1/bookings', [
            'appointment_id' => 'missing-key',
            'customer_id' => 'customer-a',
            'service_id' => 'consultation',
            'starts_at' => '2026-12-30T09:00:00+02:00',
        ], $this->manager, null);
        self::assertSame(400, $missingKey->status);

        $guest = new TenantContext('tenant-a', 'guest-a', 'guest');
        $denied = $this->request('POST', '/api/v1/bookings', [
            'appointment_id' => 'denied',
            'customer_id' => 'customer-a',
            'service_id' => 'consultation',
            'starts_at' => '2026-12-30T09:00:00+02:00',
        ], $guest, 'booking:create:denied');
        self::assertSame(403, $denied->status);

        $invalidDate = $this->request('POST', '/api/v1/bookings', [
            'appointment_id' => 'invalid-date',
            'customer_id' => 'customer-a',
            'service_id' => 'consultation',
            'starts_at' => 'not-a-date',
        ], $this->manager, 'booking:create:invalid-date');
        self::assertSame(422, $invalidDate->status);
    }

    public function testStaffOverlapIsReturnedAsConflict(): void
    {
        $first = $this->request('POST', '/api/v1/bookings', [
            'appointment_id' => 'overlap-a',
            'customer_id' => 'customer-a',
            'service_id' => 'consultation',
            'staff_id' => 'staff-a',
            'starts_at' => '2026-12-30T09:00:00+02:00',
        ], $this->manager, 'booking:create:overlap-a');
        self::assertSame(201, $first->status);

        $second = $this->request('POST', '/api/v1/bookings', [
            'appointment_id' => 'overlap-b',
            'customer_id' => 'customer-b',
            'service_id' => 'consultation',
            'staff_id' => 'staff-a',
            'starts_at' => '2026-12-30T09:15:00+02:00',
        ], $this->manager, 'booking:create:overlap-b');
        self::assertSame(409, $second->status);
    }

    /** @param array<string, mixed> $payload */
    private function request(
        string $method,
        string $path,
        array $payload,
        TenantContext $context,
        ?string $idempotencyKey,
    ): \BridgeWork\FlowCore\Http\HttpResponse {
        $headers = $idempotencyKey === null ? [] : ['Idempotency-Key' => $idempotencyKey];

        return $this->controller->handle(
            new HttpRequest($method, $path, $headers, json_encode($payload, JSON_THROW_ON_ERROR)),
            $context,
        );
    }

    /** @return array<string, mixed> */
    private function decode(\BridgeWork\FlowCore\Http\HttpResponse $response): array
    {
        $decoded = json_decode($response->body, true, 32, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
