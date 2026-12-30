<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Tests\Application;

use BridgeWork\FlowCore\Adapters\Pdo\PdoTransactionManager;
use BridgeWork\FlowCore\Adapters\Sqlite\SqliteAuditWriter;
use BridgeWork\FlowCore\Adapters\Sqlite\SqliteBookingRepository;
use BridgeWork\FlowCore\Adapters\Sqlite\SqliteIdempotencyStore;
use BridgeWork\FlowCore\Adapters\Sqlite\SqliteServiceCatalogRepository;
use BridgeWork\FlowCore\Application\BookingService;
use BridgeWork\FlowCore\Authorization\CapabilityPolicy;
use BridgeWork\FlowCore\Booking\BookingRequest;
use BridgeWork\FlowCore\Booking\BookingStatus;
use BridgeWork\FlowCore\Booking\TimeRange;
use BridgeWork\FlowCore\Catalog\ServiceDefinition;
use BridgeWork\FlowCore\Shared\IdempotencyKey;
use BridgeWork\FlowCore\Shared\Money;
use BridgeWork\FlowCore\Ports\BookingSchedulePolicy;
use DateTimeImmutable;
use DomainException;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class BookingServiceTest extends TestCase
{
    private PDO $database;
    private BookingService $service;
    private ServiceDefinition $serviceDefinition;
    private SqliteServiceCatalogRepository $services;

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
        $configurationMigration = file_get_contents(dirname(__DIR__, 2) . '/adapters/sqlite/migrations/005_business_configuration.sql');
        if ($configurationMigration === false) {
            throw new RuntimeException('Could not read the business-configuration migration.');
        }
        $this->database->exec($configurationMigration);
        $this->database->exec("INSERT INTO tenants (id, created_at) VALUES ('tenant-a', 1), ('tenant-b', 1)");

        $transactions = new PdoTransactionManager($this->database);
        $this->services = new SqliteServiceCatalogRepository($this->database);
        $this->serviceDefinition = new ServiceDefinition(
            'service-a',
            'Consultation',
            1800,
            new Money(2500, 'EGP')
        );
        $this->services->saveForTenant('tenant-a', $this->serviceDefinition);
        $this->service = new BookingService(
            new SqliteBookingRepository($this->database),
            $this->services,
            new class implements BookingSchedulePolicy {
                public function assertBookable(string $tenantId, ?string $staffId, TimeRange $requestedTime): void
                {
                }
            },
            new SqliteIdempotencyStore($this->database, $transactions),
            new SqliteAuditWriter($this->database),
            new CapabilityPolicy([
                'manager' => ['booking.create', 'booking.transition', 'booking.reschedule'],
                'reception' => ['booking.create', 'booking.transition'],
            ])
        );
    }

    public function testCreatesTransitionsAndReschedulesBookingWithAuditTrail(): void
    {
        $request = BookingRequest::forService(
            'customer-a',
            $this->serviceDefinition,
            'staff-a',
            new DateTimeImmutable('2026-12-30T09:00:00+02:00')
        );
        $created = $this->service->create(
            'tenant-a',
            'reception-a',
            'reception',
            'booking-a',
            $request,
            IdempotencyKey::fromString('booking:create:a')
        );
        $confirmed = $this->service->transition(
            'tenant-a',
            'manager-a',
            'manager',
            'booking-a',
            BookingStatus::Confirmed,
            IdempotencyKey::fromString('booking:confirm:a')
        );
        $rescheduled = $this->service->reschedule(
            'tenant-a',
            'manager-a',
            'manager',
            'booking-a',
            new TimeRange(
                new DateTimeImmutable('2026-12-30T10:00:00+02:00'),
                new DateTimeImmutable('2026-12-30T10:30:00+02:00')
            ),
            IdempotencyKey::fromString('booking:reschedule:a')
        );

        self::assertSame(1, $created->version);
        self::assertSame(BookingStatus::Confirmed, $confirmed->status);
        self::assertSame(2, $confirmed->version);
        self::assertSame(3, $rescheduled->version);
        self::assertSame(
            (new DateTimeImmutable('2026-12-30T10:00:00+02:00'))->getTimestamp(),
            $rescheduled->scheduledTime->start->getTimestamp()
        );
        self::assertSame(0, $rescheduled->scheduledTime->start->getOffset());
        self::assertSame(3, (int) $this->database->query('SELECT COUNT(*) FROM audit_events')->fetchColumn());
    }

    public function testRejectsConflictingStaffBooking(): void
    {
        $first = BookingRequest::forService(
            'customer-a',
            $this->serviceDefinition,
            'staff-a',
            new DateTimeImmutable('2026-12-30T09:00:00+02:00')
        );
        $second = BookingRequest::forService(
            'customer-b',
            $this->serviceDefinition,
            'staff-a',
            new DateTimeImmutable('2026-12-30T09:15:00+02:00')
        );
        $this->service->create(
            'tenant-a',
            'reception-a',
            'reception',
            'booking-first',
            $first,
            IdempotencyKey::fromString('booking:create:first')
        );

        $this->expectException(DomainException::class);
        $this->service->create(
            'tenant-a',
            'reception-a',
            'reception',
            'booking-second',
            $second,
            IdempotencyKey::fromString('booking:create:second')
        );
    }

    public function testRepeatedCreateReturnsOriginalBookingWithoutDuplicateAudit(): void
    {
        $request = BookingRequest::forService(
            'customer-a',
            $this->serviceDefinition,
            'staff-a',
            new DateTimeImmutable('2026-12-30T09:00:00+02:00')
        );
        $key = IdempotencyKey::fromString('booking:create:retry');
        $first = $this->service->create('tenant-a', 'reception-a', 'reception', 'booking-retry', $request, $key);
        $retry = $this->service->create('tenant-a', 'reception-a', 'reception', 'booking-retry', $request, $key);

        self::assertSame($first->id, $retry->id);
        self::assertSame(1, (int) $this->database->query('SELECT COUNT(*) FROM appointments')->fetchColumn());
        self::assertSame(1, (int) $this->database->query('SELECT COUNT(*) FROM audit_events')->fetchColumn());
    }

    public function testRejectsBookingOutsideHostSchedulePolicy(): void
    {
        $transactions = new PdoTransactionManager($this->database);
        $service = new BookingService(
            new SqliteBookingRepository($this->database),
            $this->services,
            new class implements BookingSchedulePolicy {
                public function assertBookable(string $tenantId, ?string $staffId, TimeRange $requestedTime): void
                {
                    throw new DomainException('Outside working hours.');
                }
            },
            new SqliteIdempotencyStore($this->database, $transactions),
            new SqliteAuditWriter($this->database),
            new CapabilityPolicy(['manager' => ['booking.create']])
        );
        $request = BookingRequest::forService(
            'customer-a',
            $this->serviceDefinition,
            'staff-a',
            new DateTimeImmutable('2026-12-30T09:00:00+02:00')
        );

        $this->expectException(DomainException::class);
        $service->create(
            'tenant-a',
            'manager-a',
            'manager',
            'booking-outside-hours',
            $request,
            IdempotencyKey::fromString('booking:create:outside-hours')
        );
    }

    public function testRejectsUnauthorizedBookingBeforeWriting(): void
    {
        $request = BookingRequest::forService(
            'customer-a',
            $this->serviceDefinition,
            null,
            new DateTimeImmutable('2026-12-30T09:00:00+02:00')
        );

        $this->expectException(DomainException::class);
        $this->service->create(
            'tenant-a',
            'cashier-a',
            'cashier',
            'booking-denied',
            $request,
            IdempotencyKey::fromString('booking:create:denied')
        );
    }

    public function testRejectsServiceNotConfiguredForCurrentTenant(): void
    {
        $request = BookingRequest::forService('customer-a', $this->serviceDefinition, null, new DateTimeImmutable('2026-12-30T09:00:00+02:00'));
        $this->expectException(DomainException::class);
        $this->service->create('tenant-b', 'reception-b', 'reception', 'booking-wrong-tenant-service', $request, IdempotencyKey::fromString('booking:create:wrong-tenant-service'));
    }

    public function testRejectsInactiveServiceAtBookingTime(): void
    {
        $this->services->saveForTenant('tenant-a', new ServiceDefinition('service-a', 'Consultation', 1800, new Money(2500, 'EGP'), 0, false));
        $request = BookingRequest::forService('customer-a', $this->serviceDefinition, null, new DateTimeImmutable('2026-12-30T09:00:00+02:00'));
        $this->expectException(DomainException::class);
        $this->service->create('tenant-a', 'reception-a', 'reception', 'booking-inactive-service', $request, IdempotencyKey::fromString('booking:create:inactive-service'));
    }

    public function testRejectsRequestWhenCurrentServiceDurationHasChanged(): void
    {
        $this->services->saveForTenant('tenant-a', new ServiceDefinition('service-a', 'Consultation', 3600, new Money(2500, 'EGP')));
        $request = BookingRequest::forService('customer-a', $this->serviceDefinition, null, new DateTimeImmutable('2026-12-30T09:00:00+02:00'));
        $this->expectException(DomainException::class);
        $this->service->create('tenant-a', 'reception-a', 'reception', 'booking-stale-duration', $request, IdempotencyKey::fromString('booking:create:stale-duration'));
    }

    public function testRejectsRequestWhenCurrentServiceCurrencyHasChanged(): void
    {
        $this->services->saveForTenant('tenant-a', new ServiceDefinition('service-a', 'Consultation', 1800, new Money(2500, 'USD')));
        $request = BookingRequest::forService('customer-a', $this->serviceDefinition, null, new DateTimeImmutable('2026-12-30T09:00:00+02:00'));
        $this->expectException(DomainException::class);
        $this->service->create('tenant-a', 'reception-a', 'reception', 'booking-stale-currency', $request, IdempotencyKey::fromString('booking:create:stale-currency'));
    }
    public function testTenantCannotTransitionAnotherTenantsBooking(): void
    {
        $request = BookingRequest::forService(
            'customer-a',
            $this->serviceDefinition,
            null,
            new DateTimeImmutable('2026-12-30T09:00:00+02:00')
        );
        $this->service->create(
            'tenant-a',
            'reception-a',
            'reception',
            'booking-tenant',
            $request,
            IdempotencyKey::fromString('booking:create:tenant')
        );

        $this->expectException(DomainException::class);
        $this->service->transition(
            'tenant-b',
            'manager-b',
            'manager',
            'booking-tenant',
            BookingStatus::Confirmed,
            IdempotencyKey::fromString('booking:transition:tenant')
        );
    }
}
