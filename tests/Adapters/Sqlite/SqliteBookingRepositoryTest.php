<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Tests\Adapters\Sqlite;

use BridgeWork\FlowCore\Adapters\Sqlite\SqliteBookingRepository;
use BridgeWork\FlowCore\Booking\Appointment;
use BridgeWork\FlowCore\Booking\BookingStatus;
use BridgeWork\FlowCore\Booking\TimeRange;
use BridgeWork\FlowCore\Shared\Money;
use BridgeWork\FlowCore\Ports\ConcurrencyException;
use DateTimeImmutable;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SqliteBookingRepositoryTest extends TestCase
{
    private PDO $database;
    private SqliteBookingRepository $bookings;

    protected function setUp(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('PDO SQLite driver is not installed.');
        }

        $this->database = new PDO('sqlite::memory:');
        $migrationPath = dirname(__DIR__, 3) . '/adapters/sqlite/migrations/001_initial_schema.sql';
        $migration = file_get_contents($migrationPath);
        if ($migration === false) {
            throw new RuntimeException('Could not read the SQLite reference migration.');
        }
        $this->database->exec($migration);
        $this->database->exec("INSERT INTO tenants (id, created_at) VALUES ('tenant-a', 1), ('tenant-b', 1)");
        $this->bookings = new SqliteBookingRepository($this->database);
    }

    public function testSavesAndHydratesAppointmentWithMicrosecondPrecision(): void
    {
        $appointment = $this->appointment(
            'booking-a',
            new DateTimeImmutable('2026-12-30T09:00:00.123456+02:00'),
            new DateTimeImmutable('2026-12-30T09:30:00.654321+02:00')
        );

        $saved = $this->bookings->saveForTenant('tenant-a', $appointment);
        $stored = $this->bookings->findForTenant('tenant-a', 'booking-a');

        self::assertNotNull($stored);
        self::assertSame($appointment->id, $stored->id);
        self::assertSame(1, $saved->version);
        self::assertSame(1, $stored->version);
        self::assertSame($appointment->scheduledTime->start->getTimestamp(), $stored->scheduledTime->start->getTimestamp());
        self::assertSame('123456', $stored->scheduledTime->start->format('u'));
        self::assertSame('654321', $stored->scheduledTime->end->format('u'));
        self::assertSame(2500, $stored->quotedPrice->minor);
        self::assertSame('EGP', $stored->quotedPrice->currency);
    }

    public function testReadsAreScopedToTenant(): void
    {
        $this->bookings->saveForTenant('tenant-a', $this->appointment('same-id'));
        self::assertNull($this->bookings->findForTenant('tenant-b', 'same-id'));
        self::assertNotNull($this->bookings->findForTenant('tenant-a', 'same-id'));
    }

    public function testFindsOnlyOverlappingActiveBookingsForTenantAndStaff(): void
    {
        $this->bookings->saveForTenant('tenant-a', $this->appointment('booking-a'));
        $this->bookings->saveForTenant(
            'tenant-a',
            $this->appointment('booking-cancelled', status: BookingStatus::Cancelled)
        );
        $this->bookings->saveForTenant('tenant-b', $this->appointment('booking-other-tenant'));

        $conflicts = $this->bookings->findConflictsForStaff(
            'tenant-a',
            'staff-a',
            new TimeRange(
                new DateTimeImmutable('2026-12-30T09:15:00+02:00'),
                new DateTimeImmutable('2026-12-30T09:45:00+02:00')
            )
        );

        self::assertCount(1, $conflicts);
        self::assertSame('booking-a', $conflicts[0]->id);
    }

    public function testExcludesAppointmentBeingRescheduledFromConflicts(): void
    {
        $this->bookings->saveForTenant('tenant-a', $this->appointment('booking-a'));
        $conflicts = $this->bookings->findConflictsForStaff(
            'tenant-a',
            'staff-a',
            new TimeRange(
                new DateTimeImmutable('2026-12-30T09:00:00+02:00'),
                new DateTimeImmutable('2026-12-30T09:30:00+02:00')
            ),
            'booking-a'
        );

        self::assertSame([], $conflicts);
    }

    public function testDatabaseRejectsOverlappingSave(): void
    {
        $this->bookings->saveForTenant('tenant-a', $this->appointment('booking-a'));

        $this->expectException(PDOException::class);
        $this->bookings->saveForTenant(
            'tenant-a',
            $this->appointment(
                'booking-b',
                new DateTimeImmutable('2026-12-30T09:15:00+02:00'),
                new DateTimeImmutable('2026-12-30T09:45:00+02:00')
            )
        );
    }

    public function testRejectsStaleAppointmentUpdate(): void
    {
        $initial = $this->bookings->saveForTenant('tenant-a', $this->appointment('booking-version'));
        $stale = $this->bookings->findForTenant('tenant-a', 'booking-version');
        self::assertNotNull($stale);

        $rescheduled = $initial->reschedule(new TimeRange(
            new DateTimeImmutable('2026-12-30T10:00:00+02:00'),
            new DateTimeImmutable('2026-12-30T10:30:00+02:00')
        ));
        $saved = $this->bookings->saveForTenant('tenant-a', $rescheduled);
        self::assertSame(2, $saved->version);

        $this->expectException(ConcurrencyException::class);
        $this->bookings->saveForTenant('tenant-a', $stale->transitionTo(BookingStatus::CheckedIn));
    }

    private function appointment(
        string $id,
        ?DateTimeImmutable $start = null,
        ?DateTimeImmutable $end = null,
        BookingStatus $status = BookingStatus::Confirmed,
    ): Appointment {
        $start ??= new DateTimeImmutable('2026-12-30T09:00:00+02:00');
        $end ??= new DateTimeImmutable('2026-12-30T09:30:00+02:00');

        return new Appointment(
            id: $id,
            customerId: 'customer-a',
            serviceId: 'service-a',
            staffId: 'staff-a',
            scheduledTime: new TimeRange($start, $end),
            quotedPrice: new Money(2500, 'EGP'),
            status: $status,
        );
    }
}
