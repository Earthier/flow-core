<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Tests\Application;

use BridgeWork\FlowCore\Adapters\Pdo\PdoTransactionManager;
use BridgeWork\FlowCore\Adapters\Sqlite\SqliteAuditWriter;
use BridgeWork\FlowCore\Adapters\Sqlite\SqliteBookingRepository;
use BridgeWork\FlowCore\Adapters\Sqlite\SqliteIdempotencyStore;
use BridgeWork\FlowCore\Adapters\Sqlite\SqliteVisitInvoiceRepository;
use BridgeWork\FlowCore\Adapters\Sqlite\SqliteVisitRepository;
use BridgeWork\FlowCore\Application\VisitInvoiceService;
use BridgeWork\FlowCore\Authorization\AuthorizationException;
use BridgeWork\FlowCore\Authorization\CapabilityPolicy;
use BridgeWork\FlowCore\Booking\Appointment;
use BridgeWork\FlowCore\Booking\BookingStatus;
use BridgeWork\FlowCore\Booking\TimeRange;
use BridgeWork\FlowCore\Shared\IdempotencyKey;
use BridgeWork\FlowCore\Shared\Money;
use BridgeWork\FlowCore\Visit\Visit;
use BridgeWork\FlowCore\Visit\VisitStatus;
use DateTimeImmutable;
use DomainException;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class VisitInvoiceServiceTest extends TestCase
{
    private PDO $database;
    private VisitInvoiceService $service;

    protected function setUp(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('PDO SQLite driver is not installed.');
        }

        $this->database = new PDO('sqlite::memory:');
        $this->database->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $migration = file_get_contents(dirname(__DIR__, 2) . '/adapters/sqlite/migrations/001_initial_schema.sql');
        if ($migration === false) throw new RuntimeException('Could not read SQLite migration.');
        $this->database->exec($migration);
        $invoiceMigration = file_get_contents(dirname(__DIR__, 2) . '/adapters/sqlite/migrations/002_visit_invoice_balance.sql');
        if ($invoiceMigration === false) throw new RuntimeException('Could not read invoice migration.');
        $this->database->exec($invoiceMigration);
        $this->database->exec("INSERT INTO tenants (id, created_at) VALUES ('tenant-a', 1), ('tenant-b', 1)");

        $transactions = new PdoTransactionManager($this->database);
        $visits = new SqliteVisitRepository($this->database);
        $invoices = new SqliteVisitInvoiceRepository($this->database);
        $this->service = new VisitInvoiceService(
            $visits,
            $invoices,
            new SqliteIdempotencyStore($this->database, $transactions),
            new SqliteAuditWriter($this->database),
            new CapabilityPolicy(['manager' => ['invoice.finalize'], 'reception' => []])
        );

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
        (new SqliteBookingRepository($this->database))->saveForTenant('tenant-a', $appointment);
        $visit = Visit::fromAppointment('visit-a', $appointment, new DateTimeImmutable('2026-12-30T09:01:00Z'));
        $visit = $visit->transitionTo(VisitStatus::InService, new DateTimeImmutable('2026-12-30T09:02:00Z'));
        $visit = $visit->transitionTo(VisitStatus::ServiceCompleted, new DateTimeImmutable('2026-12-30T09:30:00Z'));
        $visit = $visit->transitionTo(VisitStatus::AwaitingPayment, new DateTimeImmutable('2026-12-30T09:31:00Z'));
        $visits->saveForTenant('tenant-a', $visit);
    }

    public function testFinalizesHostCalculatedInvoiceAndWritesAudit(): void
    {
        $invoice = $this->service->finalize(
            'tenant-a',
            'manager-a',
            'manager',
            'visit-a',
            new Money(3750, 'EGP'),
            new DateTimeImmutable('2026-12-30T09:32:00Z'),
            IdempotencyKey::fromString('invoice:finalize:a')
        );

        self::assertSame(3750, $invoice->amountDue->minor);
        self::assertSame('EGP', $invoice->amountDue->currency);
        self::assertSame(1, (int) $this->database->query('SELECT COUNT(*) FROM visit_invoices')->fetchColumn());
        self::assertSame('visit.invoice.finalized', $this->database->query('SELECT event_type FROM audit_events')->fetchColumn());
    }

    public function testIdenticalRetryReturnsOriginalInvoiceWithoutDuplicateAudit(): void
    {
        $key = IdempotencyKey::fromString('invoice:finalize:retry');
        $time = new DateTimeImmutable('2026-12-30T09:32:00Z');
        $first = $this->service->finalize('tenant-a', 'manager-a', 'manager', 'visit-a', new Money(3750, 'EGP'), $time, $key);
        $retry = $this->service->finalize('tenant-a', 'manager-a', 'manager', 'visit-a', new Money(3750, 'EGP'), $time, $key);

        self::assertSame($first->amountDue->minor, $retry->amountDue->minor);
        self::assertSame(1, (int) $this->database->query('SELECT COUNT(*) FROM visit_invoices')->fetchColumn());
        self::assertSame(1, (int) $this->database->query('SELECT COUNT(*) FROM audit_events')->fetchColumn());
    }

    public function testRejectsSecondInvoiceWithDifferentKey(): void
    {
        $this->service->finalize('tenant-a', 'manager-a', 'manager', 'visit-a', new Money(3750, 'EGP'), new DateTimeImmutable('2026-12-30T09:32:00Z'), IdempotencyKey::fromString('invoice:finalize:first'));

        $this->expectException(DomainException::class);
        $this->service->finalize('tenant-a', 'manager-a', 'manager', 'visit-a', new Money(4000, 'EGP'), new DateTimeImmutable('2026-12-30T09:33:00Z'), IdempotencyKey::fromString('invoice:finalize:second'));
    }

    public function testRejectsUnauthorizedInvoiceFinalization(): void
    {
        $this->expectException(AuthorizationException::class);
        $this->service->finalize('tenant-a', 'reception-a', 'reception', 'visit-a', new Money(3750, 'EGP'), new DateTimeImmutable('2026-12-30T09:32:00Z'), IdempotencyKey::fromString('invoice:finalize:unauthorized'));
    }

    public function testTenantCannotFinalizeInvoiceForAnotherTenantVisit(): void
    {
        $this->expectException(DomainException::class);
        $this->service->finalize('tenant-b', 'manager-b', 'manager', 'visit-a', new Money(3750, 'EGP'), new DateTimeImmutable('2026-12-30T09:32:00Z'), IdempotencyKey::fromString('invoice:finalize:cross-tenant'));
    }
}
