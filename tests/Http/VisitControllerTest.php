<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Tests\Http;

use BridgeWork\FlowCore\Adapters\Pdo\PdoTransactionManager;
use BridgeWork\FlowCore\Adapters\Sqlite\SqliteAuditWriter;
use BridgeWork\FlowCore\Adapters\Sqlite\SqliteBookingRepository;
use BridgeWork\FlowCore\Adapters\Sqlite\SqliteIdempotencyStore;
use BridgeWork\FlowCore\Adapters\Sqlite\SqliteVisitRepository;
use BridgeWork\FlowCore\Application\VisitService;
use BridgeWork\FlowCore\Authorization\CapabilityPolicy;
use BridgeWork\FlowCore\Booking\Appointment;
use BridgeWork\FlowCore\Booking\BookingStatus;
use BridgeWork\FlowCore\Booking\TimeRange;
use BridgeWork\FlowCore\Http\HttpRequest;
use BridgeWork\FlowCore\Http\VisitController;
use BridgeWork\FlowCore\Identity\TenantContext;
use BridgeWork\FlowCore\Shared\Money;
use DateTimeImmutable;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class VisitControllerTest extends TestCase
{
    private PDO $db;
    private VisitController $controller;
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
        $path = dirname(__DIR__, 2) . '/adapters/sqlite/migrations/001_initial_schema.sql';
        $sql = file_get_contents($path);
        if ($sql === false) throw new RuntimeException('Cannot read the initial SQLite migration.');
        $this->db->exec($sql);
        $this->db->exec("INSERT INTO tenants(id, created_at) VALUES('tenant-a', 1), ('tenant-b', 1)");

        $bookings = new SqliteBookingRepository($this->db);
        $bookings->saveForTenant('tenant-a', new Appointment(
            'appointment-a',
            'customer-a',
            'service-a',
            null,
            new TimeRange(new DateTimeImmutable('2026-12-30T09:00:00+02:00'), new DateTimeImmutable('2026-12-30T09:30:00+02:00')),
            new Money(2500, 'EGP'),
            BookingStatus::CheckedIn,
        ));
        $transactions = new PdoTransactionManager($this->db);
        $visits = new VisitService(
            $bookings,
            new SqliteVisitRepository($this->db),
            new SqliteIdempotencyStore($this->db, $transactions),
            new SqliteAuditWriter($this->db),
            new CapabilityPolicy([
                'manager' => ['visit.open', 'visit.transition'],
                'reception' => ['visit.open'],
            ]),
        );
        $this->controller = new VisitController($visits);
        $this->manager = new TenantContext('tenant-a', 'manager-a', 'manager');
        $this->reception = new TenantContext('tenant-a', 'reception-a', 'reception');
    }

    public function testOpeningVisitIsIdempotent(): void
    {
        $payload = [
            'visit_id' => 'visit-a',
            'appointment_id' => 'appointment-a',
            'checked_in_at' => '2026-12-30T09:00:00+02:00',
        ];
        $first = $this->request('POST', '/api/v1/visits', $payload, $this->reception, 'visit:open:a');
        $retry = $this->request('POST', '/api/v1/visits', $payload, $this->reception, 'visit:open:a');

        self::assertSame(201, $first->status);
        self::assertSame(201, $retry->status);
        self::assertSame('visit-a', $this->decode($first)['visit']['id']);
        self::assertSame('checked_in', $this->decode($retry)['visit']['status']);
        self::assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM visits')->fetchColumn());
        self::assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM audit_events')->fetchColumn());
    }

    public function testVisitLifecycleTransitionsUpdateTheLinkedAppointment(): void
    {
        $opened = $this->request('POST', '/api/v1/visits', [
            'visit_id' => 'visit-b',
            'appointment_id' => 'appointment-a',
            'checked_in_at' => '2026-12-30T09:00:00+02:00',
        ], $this->reception, 'visit:open:b');
        self::assertSame(201, $opened->status);

        $started = $this->request('PATCH', '/api/v1/visits/visit-b/status', [
            'status' => 'in_service',
            'occurred_at' => '2026-12-30T09:10:00+02:00',
        ], $this->manager, 'visit:start:b');
        self::assertSame(200, $started->status);
        self::assertSame('in_service', $this->decode($started)['visit']['status']);

        $serviceCompleted = $this->request('PATCH', '/api/v1/visits/visit-b/status', [
            'status' => 'service_completed',
            'occurred_at' => '2026-12-30T10:00:00+02:00',
        ], $this->manager, 'visit:service-complete:b');
        self::assertSame(200, $serviceCompleted->status);

        $awaitingPayment = $this->request('PATCH', '/api/v1/visits/visit-b/status', [
            'status' => 'awaiting_payment',
            'occurred_at' => '2026-12-30T10:05:00+02:00',
        ], $this->manager, 'visit:awaiting-payment:b');
        self::assertSame(200, $awaitingPayment->status);

        $completed = $this->request('PATCH', '/api/v1/visits/visit-b/status', [
            'status' => 'completed',
            'occurred_at' => '2026-12-30T10:15:00+02:00',
        ], $this->manager, 'visit:complete:b');
        self::assertSame(200, $completed->status);
        self::assertSame('completed', $this->decode($completed)['visit']['status']);
        self::assertSame(5, (int) $this->db->query('SELECT COUNT(*) FROM audit_events')->fetchColumn());

        $appointment = $this->db->query("SELECT status FROM appointments WHERE id = 'appointment-a'")->fetchColumn();
        self::assertSame('completed', $appointment);
    }

    public function testMissingKeyAuthorizationAndInvalidStatusAreRejected(): void
    {
        $missingKey = $this->request('POST', '/api/v1/visits', [
            'visit_id' => 'visit-no-key',
            'appointment_id' => 'appointment-a',
            'checked_in_at' => '2026-12-30T09:00:00+02:00',
        ], $this->reception, null);
        self::assertSame(400, $missingKey->status);

        $guest = new TenantContext('tenant-a', 'guest-a', 'guest');
        $denied = $this->request('POST', '/api/v1/visits', [
            'visit_id' => 'visit-denied',
            'appointment_id' => 'appointment-a',
            'checked_in_at' => '2026-12-30T09:00:00+02:00',
        ], $guest, 'visit:denied');
        self::assertSame(403, $denied->status);

        $invalid = $this->request('PATCH', '/api/v1/visits/visit-a/status', [
            'status' => 'unknown',
            'occurred_at' => '2026-12-30T09:00:00+02:00',
        ], $this->manager, 'visit:invalid');
        self::assertSame(422, $invalid->status);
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
