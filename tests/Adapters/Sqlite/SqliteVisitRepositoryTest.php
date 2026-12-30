<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Tests\Adapters\Sqlite;

use BridgeWork\FlowCore\Adapters\Sqlite\SqliteVisitRepository;
use BridgeWork\FlowCore\Booking\Appointment;
use BridgeWork\FlowCore\Booking\BookingStatus;
use BridgeWork\FlowCore\Booking\TimeRange;
use BridgeWork\FlowCore\Ports\ConcurrencyException;
use BridgeWork\FlowCore\Shared\Money;
use BridgeWork\FlowCore\Visit\Visit;
use BridgeWork\FlowCore\Visit\VisitStatus;
use DateTimeImmutable;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SqliteVisitRepositoryTest extends TestCase
{
    private PDO $database;
    private SqliteVisitRepository $visits;

    protected function setUp(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('PDO SQLite driver is not installed.');
        }

        $this->database = new PDO('sqlite::memory:');
        $this->database->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $migrationPath = dirname(__DIR__, 3) . '/adapters/sqlite/migrations/001_initial_schema.sql';
        $migration = file_get_contents($migrationPath);
        if ($migration === false) {
            throw new RuntimeException('Could not read the SQLite reference migration.');
        }
        $this->database->exec($migration);
        $this->database->exec("INSERT INTO tenants (id, created_at) VALUES ('tenant-a', 1), ('tenant-b', 1)");
        $appointment = new Appointment(
            'appointment-a',
            'customer-a',
            'service-a',
            'staff-a',
            new TimeRange(
                new DateTimeImmutable('2026-12-30T09:00:00Z'),
                new DateTimeImmutable('2026-12-30T09:30:00Z')
            ),
            new Money(2500, 'EGP'),
            BookingStatus::CheckedIn
        );
        $this->database->prepare(
            "INSERT INTO appointments
             (tenant_id, id, customer_id, service_id, staff_id, starts_at, ends_at, price_minor, currency, status, version, created_at, updated_at)
             VALUES ('tenant-a', :id, :customer, :service, :staff, 1, 2, 2500, 'EGP', 'checked_in', 1, 1, 1)"
        )->execute([
            'id' => $appointment->id,
            'customer' => $appointment->customerId,
            'service' => $appointment->serviceId,
            'staff' => $appointment->staffId,
        ]);
        $this->visits = new SqliteVisitRepository($this->database);
    }

    public function testPersistsAndHydratesVisitMilestones(): void
    {
        $visit = Visit::fromAppointment(
            'visit-a',
            new Appointment(
                'appointment-a',
                'customer-a',
                'service-a',
                'staff-a',
                new TimeRange(
                    new DateTimeImmutable('2026-12-30T09:00:00Z'),
                    new DateTimeImmutable('2026-12-30T09:30:00Z')
                ),
                new Money(2500, 'EGP'),
                BookingStatus::CheckedIn
            ),
            new DateTimeImmutable('2026-12-30T09:05:00.123456Z')
        );
        $visit = $visit->transitionTo(VisitStatus::InService, new DateTimeImmutable('2026-12-30T09:10:00Z'));
        $saved = $this->visits->saveForTenant('tenant-a', $visit);
        $loaded = $this->visits->findForTenant('tenant-a', 'visit-a');

        self::assertNotNull($loaded);
        self::assertSame(1, $saved->version);
        self::assertSame(VisitStatus::InService, $loaded->status);
        self::assertSame('123456', $loaded->checkedInAt->format('u'));
        self::assertSame('visit-a', $this->visits->findForAppointment('tenant-a', 'appointment-a')?->id);
    }

    public function testUsesOptimisticLockingForVisitTransitions(): void
    {
        $appointment = new Appointment(
            'appointment-a',
            'customer-a',
            'service-a',
            'staff-a',
            new TimeRange(
                new DateTimeImmutable('2026-12-30T09:00:00Z'),
                new DateTimeImmutable('2026-12-30T09:30:00Z')
            ),
            new Money(2500, 'EGP'),
            BookingStatus::CheckedIn
        );
        $initial = $this->visits->saveForTenant(
            'tenant-a',
            Visit::fromAppointment('visit-a', $appointment, new DateTimeImmutable('2026-12-30T09:05:00Z'))
        );
        $stale = $this->visits->findForTenant('tenant-a', 'visit-a');
        self::assertNotNull($stale);

        $updated = $initial->transitionTo(VisitStatus::InService, new DateTimeImmutable('2026-12-30T09:10:00Z'));
        $saved = $this->visits->saveForTenant('tenant-a', $updated);
        self::assertSame(2, $saved->version);

        $this->expectException(ConcurrencyException::class);
        $this->visits->saveForTenant(
            'tenant-a',
            $stale->transitionTo(VisitStatus::Voided, new DateTimeImmutable('2026-12-30T09:15:00Z'))
        );
    }

    public function testVisitCannotBeLoadedAcrossTenantBoundary(): void
    {
        $appointment = new Appointment(
            'appointment-a',
            'customer-a',
            'service-a',
            null,
            new TimeRange(
                new DateTimeImmutable('2026-12-30T09:00:00Z'),
                new DateTimeImmutable('2026-12-30T09:30:00Z')
            ),
            new Money(2500, 'EGP'),
            BookingStatus::CheckedIn
        );
        $visit = Visit::fromAppointment('visit-a', $appointment, new DateTimeImmutable('2026-12-30T09:05:00Z'));
        $this->visits->saveForTenant('tenant-a', $visit);

        self::assertNull($this->visits->findForTenant('tenant-b', 'visit-a'));
        self::assertNull($this->visits->findForAppointment('tenant-b', 'appointment-a'));
    }
}
