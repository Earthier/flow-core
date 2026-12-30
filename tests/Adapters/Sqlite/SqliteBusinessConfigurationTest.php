<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Tests\Adapters\Sqlite;

use BridgeWork\FlowCore\Adapters\Sqlite\SqliteBookingSchedulePolicy;
use BridgeWork\FlowCore\Adapters\Sqlite\SqliteScheduleBlockRepository;
use BridgeWork\FlowCore\Adapters\Sqlite\SqliteServiceCatalogRepository;
use BridgeWork\FlowCore\Adapters\Sqlite\SqliteStaffDirectoryRepository;
use BridgeWork\FlowCore\Adapters\Sqlite\SqliteStaffScheduleRepository;
use BridgeWork\FlowCore\Adapters\Sqlite\SqliteTenantBusinessHoursRepository;
use BridgeWork\FlowCore\Booking\ScheduleBlock;
use BridgeWork\FlowCore\Booking\TimeRange;
use BridgeWork\FlowCore\Booking\WeeklySchedule;
use BridgeWork\FlowCore\Catalog\ServiceDefinition;
use BridgeWork\FlowCore\Catalog\StaffMember;
use BridgeWork\FlowCore\Shared\Money;
use DateTimeImmutable;
use DomainException;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SqliteBusinessConfigurationTest extends TestCase
{
    private PDO $db;
    private SqliteServiceCatalogRepository $services;
    private SqliteStaffDirectoryRepository $staff;
    private SqliteStaffScheduleRepository $staffSchedules;
    private SqliteTenantBusinessHoursRepository $hours;
    private SqliteScheduleBlockRepository $blocks;

    protected function setUp(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('PDO SQLite driver is not installed.');
        }

        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->exec('PRAGMA foreign_keys=ON');

        foreach (['001_initial_schema.sql', '005_business_configuration.sql', '006_schedule_blocks.sql'] as $file) {
            $path = dirname(__DIR__, 3) . '/adapters/sqlite/migrations/' . $file;
            $sql = file_get_contents($path);
            if ($sql === false) {
                throw new RuntimeException('Cannot read ' . $file);
            }
            $this->db->exec($sql);
        }

        $this->db->exec("INSERT INTO tenants(id, created_at) VALUES('tenant-a', 1), ('tenant-b', 1)");
        $this->services = new SqliteServiceCatalogRepository($this->db);
        $this->staff = new SqliteStaffDirectoryRepository($this->db);
        $this->staffSchedules = new SqliteStaffScheduleRepository($this->db);
        $this->hours = new SqliteTenantBusinessHoursRepository($this->db);
        $this->blocks = new SqliteScheduleBlockRepository($this->db);
    }

    public function testCatalogAndStaffAreTenantScopedAndFilterInactiveRecords(): void
    {
        $this->services->saveForTenant('tenant-a', new ServiceDefinition('svc', 'Consultation', 1800, new Money(2500, 'EGP'), 300));
        $this->services->saveForTenant('tenant-a', new ServiceDefinition('off', 'Archived', 600, new Money(0, 'EGP'), 0, false));

        self::assertSame(2500, $this->services->findForTenant('tenant-a', 'svc')?->basePrice->minor);
        self::assertNull($this->services->findForTenant('tenant-b', 'svc'));
        self::assertCount(1, $this->services->listForTenant('tenant-a', true));

        $this->staff->saveForTenant('tenant-a', new StaffMember('staff', 'Alex'));
        self::assertSame('Alex', $this->staff->findForTenant('tenant-a', 'staff')?->name);
        self::assertNull($this->staff->findForTenant('tenant-b', 'staff'));
    }

    public function testSchedulesRoundTripWithTimezoneAndWindows(): void
    {
        $this->staff->saveForTenant('tenant-a', new StaffMember('staff', 'Alex'));
        $schedule = new WeeklySchedule([1 => [['09:00', '12:00'], ['13:00', '17:00']]], 'Africa/Cairo');

        $this->hours->saveForTenant('tenant-a', $schedule);
        $this->staffSchedules->saveForTenantStaff('tenant-a', 'staff', $schedule);

        self::assertSame('Africa/Cairo', $this->hours->findForTenant('tenant-a')?->timezone());
        self::assertSame($schedule->windows(), $this->hours->findForTenant('tenant-a')?->windows());
        self::assertSame($schedule->windows(), $this->staffSchedules->findForTenantStaff('tenant-a', 'staff')?->windows());
        self::assertNull($this->hours->findForTenant('tenant-b'));
    }

    public function testSchedulePolicyChecksBusinessAndStaffHoursAndActiveState(): void
    {
        $this->staff->saveForTenant('tenant-a', new StaffMember('staff', 'Alex'));
        $this->hours->saveForTenant('tenant-a', new WeeklySchedule([3 => [['09:00', '18:00']]], 'Africa/Cairo'));
        $this->staffSchedules->saveForTenantStaff('tenant-a', 'staff', new WeeklySchedule([3 => [['10:00', '16:00']]], 'Africa/Cairo'));

        $policy = $this->policy();
        $inside = $this->range('10:00', '10:30');
        $policy->assertBookable('tenant-a', 'staff', $inside);
        $policy->assertBookable('tenant-a', null, $inside);

        try {
            $policy->assertBookable('tenant-a', 'staff', $this->range('16:00', '16:30'));
            self::fail('Expected staff schedule rejection.');
        } catch (DomainException) {
        }

        $this->staff->saveForTenant('tenant-a', new StaffMember('staff', 'Alex', false));
        $this->expectException(DomainException::class);
        $policy->assertBookable('tenant-a', 'staff', $inside);
    }

    public function testScheduleBlocksRoundTripAndRemainTenantScoped(): void
    {
        $this->staff->saveForTenant('tenant-a', new StaffMember('staff', 'Alex'));
        $block = new ScheduleBlock('closure-a', null, $this->range('11:00', '12:00'), 'Public holiday');
        $this->blocks->saveForTenant('tenant-a', $block);

        $matches = $this->blocks->findOverlappingForTenant('tenant-a', 'staff', $this->range('11:30', '12:30'));
        self::assertCount(1, $matches);
        self::assertSame('closure-a', $matches[0]->id);
        self::assertNull($matches[0]->staffId);
        self::assertCount(0, $this->blocks->findOverlappingForTenant('tenant-b', 'staff', $this->range('11:30', '12:30')));
        self::assertCount(0, $this->blocks->findOverlappingForTenant('tenant-a', null, $this->range('12:00', '12:30')));
        self::assertTrue($this->blocks->deleteForTenant('tenant-a', 'closure-a'));
        self::assertFalse($this->blocks->deleteForTenant('tenant-a', 'closure-a'));
    }

    public function testBookingPolicyRejectsTenantWideClosure(): void
    {
        $this->configureWednesdaySchedules(['staff-a' => 'Alex']);
        $this->blocks->saveForTenant('tenant-a', new ScheduleBlock('closed', null, $this->range('11:00', '12:00'), 'Business closed'));

        $this->expectException(DomainException::class);
        $this->policy()->assertBookable('tenant-a', 'staff-a', $this->range('11:30', '12:00'));
    }

    public function testBookingPolicyRejectsStaffTimeOffButAllowsAnotherStaffMember(): void
    {
        $this->configureWednesdaySchedules(['staff-a' => 'Alex', 'staff-b' => 'Blair']);
        $this->blocks->saveForTenant('tenant-a', new ScheduleBlock('leave-a', 'staff-a', $this->range('14:00', '15:00'), 'Approved time off'));

        $this->policy()->assertBookable('tenant-a', 'staff-b', $this->range('14:00', '14:30'));

        $this->expectException(DomainException::class);
        $this->policy()->assertBookable('tenant-a', 'staff-a', $this->range('14:00', '14:30'));
    }

    /** @param array<string, string> $members */
    private function configureWednesdaySchedules(array $members): void
    {
        $this->hours->saveForTenant('tenant-a', new WeeklySchedule([3 => [['09:00', '18:00']]], 'Africa/Cairo'));
        foreach ($members as $staffId => $name) {
            $this->staff->saveForTenant('tenant-a', new StaffMember($staffId, $name));
            $this->staffSchedules->saveForTenantStaff($this->tenantId(), $staffId, new WeeklySchedule([3 => [['09:00', '18:00']]], 'Africa/Cairo'));
        }
    }

    private function policy(): SqliteBookingSchedulePolicy
    {
        return new SqliteBookingSchedulePolicy($this->hours, $this->staff, $this->staffSchedules, $this->blocks);
    }

    private function range(string $start, string $end): TimeRange
    {
        return new TimeRange(
            new DateTimeImmutable('2026-12-30T' . $start . ':00+02:00'),
            new DateTimeImmutable('2026-12-30T' . $end . ':00+02:00'),
        );
    }

}
