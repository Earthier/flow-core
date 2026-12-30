<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Tests\Http;

use BridgeWork\FlowCore\Adapters\Pdo\PdoTransactionManager;
use BridgeWork\FlowCore\Adapters\Sqlite\SqliteAuditWriter;
use BridgeWork\FlowCore\Adapters\Sqlite\SqliteScheduleBlockRepository;
use BridgeWork\FlowCore\Adapters\Sqlite\SqliteServiceCatalogRepository;
use BridgeWork\FlowCore\Adapters\Sqlite\SqliteStaffDirectoryRepository;
use BridgeWork\FlowCore\Adapters\Sqlite\SqliteStaffScheduleRepository;
use BridgeWork\FlowCore\Adapters\Sqlite\SqliteTenantBusinessHoursRepository;
use BridgeWork\FlowCore\Application\BusinessConfigurationService;
use BridgeWork\FlowCore\Authorization\CapabilityPolicy;
use BridgeWork\FlowCore\Http\BusinessConfigurationController;
use BridgeWork\FlowCore\Http\HttpRequest;
use BridgeWork\FlowCore\Identity\TenantContext;
use DateTimeImmutable;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class BusinessConfigurationControllerTest extends TestCase
{
    private PDO $db;
    private BusinessConfigurationController $controller;
    private TenantContext $manager;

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

        $transactions = new PdoTransactionManager($this->db);
        $configuration = new BusinessConfigurationService(
            new SqliteServiceCatalogRepository($this->db),
            new SqliteStaffDirectoryRepository($this->db),
            new SqliteTenantBusinessHoursRepository($this->db),
            new SqliteStaffScheduleRepository($this->db),
            new SqliteScheduleBlockRepository($this->db),
            $transactions,
            new SqliteAuditWriter($this->db),
            new CapabilityPolicy([
                'manager' => [
                    'service.read', 'service.manage',
                    'staff.read', 'staff.manage',
                    'schedule.read', 'schedule.manage',
                ],
                'reception' => ['service.read', 'staff.read', 'schedule.read'],
            ]),
        );
        $this->controller = new BusinessConfigurationController($configuration);
        $this->manager = new TenantContext('tenant-a', 'manager-a', 'manager');
    }

    public function testServiceAndStaffEndpointsPersistTenantScopedRecords(): void
    {
        $service = $this->request('PUT', '/api/v1/services/consultation', [
            'name' => 'Consultation',
            'duration_seconds' => 1800,
            'base_price_minor' => 2500,
            'currency' => 'EGP',
            'buffer_seconds' => 300,
            'active' => true,
        ]);
        self::assertSame(200, $service->status);
        self::assertSame('consultation', $this->decode($service)['service']['id']);

        $services = $this->request('GET', '/api/v1/services');
        self::assertSame(200, $services->status);
        self::assertCount(1, $this->decode($services)['services']);

        $staff = $this->request('PUT', '/api/v1/staff/staff-a', ['name' => 'Alex', 'active' => true]);
        self::assertSame(200, $staff->status);
        self::assertSame('Alex', $this->decode($staff)['staff_member']['name']);

        $staffList = $this->request('GET', '/api/v1/staff');
        self::assertSame(200, $staffList->status);
        self::assertCount(1, $this->decode($staffList)['staff']);

        $otherTenant = new TenantContext('tenant-b', 'manager-b', 'manager');
        $empty = $this->controller->handle(new HttpRequest('GET', '/api/v1/services'), $otherTenant, $this->now());
        self::assertCount(0, $this->decode($empty)['services']);
        self::assertSame(2, (int) $this->db->query('SELECT COUNT(*) FROM audit_events')->fetchColumn());
    }

    public function testBusinessHoursStaffSchedulesAndScheduleBlocksCanBeManaged(): void
    {
        $hours = $this->request('PUT', '/api/v1/business-hours', [
            'timezone' => 'Africa/Cairo',
            'windows' => [3 => [['09:00', '18:00']]],
        ]);
        self::assertSame(200, $hours->status);
        self::assertSame('Africa/Cairo', $this->decode($hours)['schedule']['timezone']);

        $this->request('PUT', '/api/v1/staff/staff-a', ['name' => 'Alex', 'active' => true]);
        $schedule = $this->request('PUT', '/api/v1/staff/staff-a/schedule', [
            'timezone' => 'Africa/Cairo',
            'windows' => [3 => [['10:00', '16:00']]],
        ]);
        self::assertSame(200, $schedule->status);
        self::assertSame([['10:00', '16:00']], $this->decode($schedule)['schedule']['windows'][3]);

        $block = $this->request('PUT', '/api/v1/schedule-blocks/leave-a', [
            'staff_id' => 'staff-a',
            'starts_at' => '2026-12-30T12:00:00+02:00',
            'ends_at' => '2026-12-30T13:00:00+02:00',
            'reason' => 'Approved time off',
        ]);
        self::assertSame(200, $block->status);
        self::assertSame('staff-a', $this->decode($block)['schedule_block']['staff_id']);

        self::assertSame(204, $this->request('DELETE', '/api/v1/schedule-blocks/leave-a')->status);
        self::assertSame(404, $this->request('DELETE', '/api/v1/schedule-blocks/leave-a')->status);
        self::assertSame(5, (int) $this->db->query('SELECT COUNT(*) FROM audit_events')->fetchColumn());
    }

    public function testInvalidAndUnauthorizedRequestsReturnSafeResponses(): void
    {
        $guest = new TenantContext('tenant-a', 'guest-a', 'guest');
        $denied = $this->controller->handle(new HttpRequest('GET', '/api/v1/services'), $guest, $this->now());
        self::assertSame(403, $denied->status);

        $malformed = $this->controller->handle(
            new HttpRequest('PUT', '/api/v1/services/bad', [], '{not-json'),
            $this->manager,
            $this->now(),
        );
        self::assertSame(400, $malformed->status);

        $invalid = $this->request('PUT', '/api/v1/services/bad', [
            'name' => 'Invalid duration',
            'duration_seconds' => 0,
            'base_price_minor' => 100,
            'currency' => 'EGP',
        ]);
        self::assertSame(422, $invalid->status);

        self::assertSame(405, $this->request('POST', '/api/v1/services')->status);
        self::assertSame(404, $this->request('GET', '/api/v1/unknown')->status);
        self::assertSame(422, $this->request('PUT', '/api/v1/schedule-blocks/bad-date', [
            'staff_id' => null,
            'starts_at' => 'not-a-date',
            'ends_at' => '2026-12-30T13:00:00+02:00',
            'reason' => 'Invalid date test',
        ])->status);
    }

    /** @param array<string, mixed>|null $payload */
    private function request(string $method, string $path, ?array $payload = null): \BridgeWork\FlowCore\Http\HttpResponse
    {
        $body = $payload === null ? '' : json_encode($payload, JSON_THROW_ON_ERROR);

        return $this->controller->handle(new HttpRequest($method, $path, [], $body), $this->manager, $this->now());
    }

    /** @return array<string, mixed> */
    private function decode(\BridgeWork\FlowCore\Http\HttpResponse $response): array
    {
        $decoded = json_decode($response->body, true, 32, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-30T08:00:00+02:00');
    }
}
