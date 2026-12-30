<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Tests\Application;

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
use BridgeWork\FlowCore\Shared\IdempotencyKey;
use BridgeWork\FlowCore\Shared\Money;
use BridgeWork\FlowCore\Visit\VisitStatus;
use DateTimeImmutable;
use DomainException;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class VisitServiceTest extends TestCase
{
    private PDO $database;
    private VisitService $service;
    private SqliteBookingRepository $bookings;

    protected function setUp(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('PDO SQLite driver is not installed.');
        }

        $this->database = new PDO('sqlite::memory:');
        $this->database->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $migrationPath = dirname(__DIR__, 2) . '/adapters/sqlite/migrations/001_initial_schema.sql';
        $migration = file_get_contents($migrationPath);
        if ($migration === false) {
            throw new RuntimeException('Could not read the SQLite reference migration.');
        }
        $this->database->exec($migration);
        $this->database->exec("INSERT INTO tenants (id, created_at) VALUES ('tenant-a', 1), ('tenant-b', 1)");

        $transactions = new PdoTransactionManager($this->database);
        $this->bookings = new SqliteBookingRepository($this->database);
        $this->service = new VisitService(
            $this->bookings,
            new SqliteVisitRepository($this->database),
            new SqliteIdempotencyStore($this->database, $transactions),
            new SqliteAuditWriter($this->database),
            new CapabilityPolicy([
                'manager' => ['visit.open', 'visit.transition'],
                'reception' => ['visit.open'],
                'staff' => ['visit.transition'],
            ])
        );
        $this->bookings->saveForTenant('tenant-a', $this->checkedInAppointment());
    }

    public function testOpensAndMovesVisitThroughServiceAndPaymentMilestones(): void
    {
        $visit = $this->service->openFromCheckedInAppointment(
            'tenant-a',
            'reception-a',
            'reception',
            'visit-a',
            'appointment-a',
            new DateTimeImmutable('2026-12-30T09:05:00Z'),
            IdempotencyKey::fromString('visit:open:a')
        );
        $visit = $this->service->transition(
            'tenant-a',
            'staff-a',
            'staff',
            'visit-a',
            VisitStatus::InService,
            new DateTimeImmutable('2026-12-30T09:10:00Z'),
            IdempotencyKey::fromString('visit:start:a')
        );
        self::assertSame(BookingStatus::InService, $this->bookings->findForTenant('tenant-a', 'appointment-a')?->status);
        $visit = $this->service->transition(
            'tenant-a',
            'staff-a',
            'staff',
            'visit-a',
            VisitStatus::ServiceCompleted,
            new DateTimeImmutable('2026-12-30T09:40:00Z'),
            IdempotencyKey::fromString('visit:service-complete:a')
        );
        self::assertSame(BookingStatus::Completed, $this->bookings->findForTenant('tenant-a', 'appointment-a')?->status);
        $visit = $this->service->transition(
            'tenant-a',
            'manager-a',
            'manager',
            'visit-a',
            VisitStatus::AwaitingPayment,
            new DateTimeImmutable('2026-12-30T09:41:00Z'),
            IdempotencyKey::fromString('visit:await-payment:a')
        );
        $visit = $this->service->transition(
            'tenant-a',
            'manager-a',
            'manager',
            'visit-a',
            VisitStatus::Completed,
            new DateTimeImmutable('2026-12-30T09:45:00Z'),
            IdempotencyKey::fromString('visit:complete:a')
        );

        self::assertSame(VisitStatus::Completed, $visit->status);
        self::assertSame(5, $visit->version);
        self::assertSame(5, (int) $this->database->query('SELECT COUNT(*) FROM audit_events')->fetchColumn());
    }

    public function testRepeatedVisitOpenDoesNotDuplicateVisitOrAudit(): void
    {
        $key = IdempotencyKey::fromString('visit:open:retry');
        $time = new DateTimeImmutable('2026-12-30T09:05:00Z');
        $first = $this->service->openFromCheckedInAppointment(
            'tenant-a', 'reception-a', 'reception', 'visit-retry', 'appointment-a', $time, $key
        );
        $retry = $this->service->openFromCheckedInAppointment(
            'tenant-a', 'reception-a', 'reception', 'visit-retry', 'appointment-a', $time, $key
        );

        self::assertSame($first->id, $retry->id);
        self::assertSame(1, (int) $this->database->query('SELECT COUNT(*) FROM visits')->fetchColumn());
        self::assertSame(1, (int) $this->database->query('SELECT COUNT(*) FROM audit_events')->fetchColumn());
    }

    public function testRejectsVisitForAppointmentNotCheckedIn(): void
    {
        $pending = new Appointment(
            'appointment-pending',
            'customer-a',
            'service-a',
            null,
            new TimeRange(
                new DateTimeImmutable('2026-12-30T10:00:00Z'),
                new DateTimeImmutable('2026-12-30T10:30:00Z')
            ),
            new Money(2500, 'EGP'),
            BookingStatus::Pending
        );
        $this->bookings->saveForTenant('tenant-a', $pending);

        $this->expectException(DomainException::class);
        $this->service->openFromCheckedInAppointment(
            'tenant-a',
            'reception-a',
            'reception',
            'visit-pending',
            'appointment-pending',
            new DateTimeImmutable('2026-12-30T10:05:00Z'),
            IdempotencyKey::fromString('visit:open:pending')
        );
    }

    public function testTenantCannotOpenVisitForAnotherTenantsAppointment(): void
    {
        $this->expectException(DomainException::class);
        $this->service->openFromCheckedInAppointment(
            'tenant-b',
            'reception-b',
            'reception',
            'visit-cross-tenant',
            'appointment-a',
            new DateTimeImmutable('2026-12-30T09:05:00Z'),
            IdempotencyKey::fromString('visit:open:cross-tenant')
        );
    }

    public function testRejectsUnauthorizedVisitTransition(): void
    {
        $this->service->openFromCheckedInAppointment(
            'tenant-a',
            'reception-a',
            'reception',
            'visit-a',
            'appointment-a',
            new DateTimeImmutable('2026-12-30T09:05:00Z'),
            IdempotencyKey::fromString('visit:open:unauthorized')
        );

        $this->expectException(DomainException::class);
        $this->service->transition(
            'tenant-a',
            'reception-a',
            'reception',
            'visit-a',
            VisitStatus::InService,
            new DateTimeImmutable('2026-12-30T09:10:00Z'),
            IdempotencyKey::fromString('visit:start:unauthorized')
        );
    }

    private function checkedInAppointment(): Appointment
    {
        return new Appointment(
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
    }
}
