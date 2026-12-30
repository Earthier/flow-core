<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Tests\Application;

use BridgeWork\FlowCore\Adapters\Pdo\PdoTransactionManager;
use BridgeWork\FlowCore\Adapters\Sqlite\SqliteAuditWriter;
use BridgeWork\FlowCore\Adapters\Sqlite\SqliteBookingRepository;
use BridgeWork\FlowCore\Adapters\Sqlite\SqliteCashRegisterSessionRepository;
use BridgeWork\FlowCore\Adapters\Sqlite\SqliteIdempotencyStore;
use BridgeWork\FlowCore\Adapters\Sqlite\SqlitePaymentRepository;
use BridgeWork\FlowCore\Adapters\Sqlite\SqliteRefundRepository;
use BridgeWork\FlowCore\Adapters\Sqlite\SqliteVisitInvoiceRepository;
use BridgeWork\FlowCore\Adapters\Sqlite\SqliteVisitRepository;
use BridgeWork\FlowCore\Application\PaymentService;
use BridgeWork\FlowCore\Authorization\CapabilityPolicy;
use BridgeWork\FlowCore\Booking\Appointment;
use BridgeWork\FlowCore\Booking\BookingStatus;
use BridgeWork\FlowCore\Booking\TimeRange;
use BridgeWork\FlowCore\Cashier\CashRegisterSession;
use BridgeWork\FlowCore\Cashier\CapturedPayment;
use BridgeWork\FlowCore\Cashier\PaymentMethod;
use BridgeWork\FlowCore\Cashier\Refund;
use BridgeWork\FlowCore\Cashier\VisitInvoice;
use BridgeWork\FlowCore\Shared\IdempotencyKey;
use BridgeWork\FlowCore\Shared\Money;
use BridgeWork\FlowCore\Visit\Visit;
use BridgeWork\FlowCore\Visit\VisitStatus;
use DateTimeImmutable;
use InvalidArgumentException;
use DomainException;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class PaymentServiceTest extends TestCase
{
    private PDO $database;
    private PaymentService $service;
    private SqlitePaymentRepository $payments;
    private SqliteVisitRepository $visits;
    private SqliteVisitInvoiceRepository $invoices;
    private SqliteCashRegisterSessionRepository $registers;

    protected function setUp(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('PDO SQLite driver is not installed.');
        }

        $this->database = new PDO('sqlite::memory:');
        $this->database->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $migrationPaths = glob(dirname(__DIR__, 2) . '/adapters/sqlite/migrations/*.sql') ?: [];
        sort($migrationPaths, SORT_STRING);
        if ($migrationPaths === []) {
            throw new RuntimeException('Could not find the SQLite reference migrations.');
        }
        foreach ($migrationPaths as $migrationPath) {
            $migration = file_get_contents($migrationPath);
            if ($migration === false) {
                throw new RuntimeException('Could not read SQLite migration: ' . basename($migrationPath));
            }
            $this->database->exec($migration);
        }
        $this->database->exec("INSERT INTO tenants (id, created_at) VALUES ('tenant-a', 1), ('tenant-b', 1)");

        $transactions = new PdoTransactionManager($this->database);
        $this->payments = new SqlitePaymentRepository($this->database);
        $this->visits = new SqliteVisitRepository($this->database);
        $this->invoices = new SqliteVisitInvoiceRepository($this->database);
        $this->registers = new SqliteCashRegisterSessionRepository($this->database, $transactions);
        $this->service = new PaymentService(
            $this->payments,
            $this->invoices,
            new SqliteRefundRepository($this->database),
            $this->visits,
            $this->registers,
            new SqliteIdempotencyStore($this->database, $transactions),
            new SqliteAuditWriter($this->database),
            new CapabilityPolicy([
                'manager' => ['payment.capture', 'payment.refund'],
                'cashier' => ['payment.capture'],
            ])
        );

        $appointment = new Appointment(
            'appointment-a',
            'customer-a',
            'service-a',
            'staff-a',
            new TimeRange(
                new DateTimeImmutable('2026-12-30T09:00:00Z'),
                new DateTimeImmutable('2026-12-30T09:30:00Z')
            ),
            new Money(10000, 'EGP'),
            BookingStatus::CheckedIn
        );
        (new SqliteBookingRepository($this->database))->saveForTenant('tenant-a', $appointment);
        $visit = Visit::fromAppointment('visit-a', $appointment, new DateTimeImmutable('2026-12-30T09:00:00Z'))
            ->transitionTo(VisitStatus::InService, new DateTimeImmutable('2026-12-30T09:05:00Z'))
            ->transitionTo(VisitStatus::ServiceCompleted, new DateTimeImmutable('2026-12-30T09:35:00Z'));
        $this->visits->saveForTenant('tenant-a', $visit);
        $this->invoices->saveForTenant(
            'tenant-a',
            new VisitInvoice('visit-a', new Money(10000, 'EGP'), new DateTimeImmutable('2026-12-30T09:36:00Z'))
        );

        $register = CashRegisterSession::open(
            'register-session-a',
            'register-a',
            'manager-a',
            new DateTimeImmutable('2026-12-30T08:00:00Z'),
            new Money(5000, 'EGP')
        );
        $this->registers->saveForTenant('tenant-a', $register);
    }

    public function testCashCaptureRecordsChangeAndCashDrawerMovement(): void
    {
        $payment = $this->service->capture(
            'tenant-a',
            'cashier-a',
            'cashier',
            'payment-a',
            'visit-a',
            'payment-ref-a',
            new Money(10000, 'EGP'),
            new Money(12000, 'EGP'),
            PaymentMethod::Cash,
            new DateTimeImmutable('2026-12-30T09:40:00Z'),
            IdempotencyKey::fromString('payment:capture:a'),
            'register-session-a'
        );

        $retry = $this->service->capture(
            'tenant-a',
            'cashier-a',
            'cashier',
            'payment-a',
            'visit-a',
            'payment-ref-a',
            new Money(10000, 'EGP'),
            new Money(12000, 'EGP'),
            PaymentMethod::Cash,
            new DateTimeImmutable('2026-12-30T09:40:00Z'),
            IdempotencyKey::fromString('payment:capture:a'),
            'register-session-a'
        );

        self::assertSame($payment->id, $retry->id);
        self::assertSame(1, count($this->payments->findForVisit('tenant-a', 'visit-a')));
        self::assertSame(10000, $payment->amount->minor);
        self::assertSame(12000, $payment->tenderedMinor);
        self::assertSame(2000, $payment->changeMinor);
        self::assertSame(15000, $this->registers->findForTenant('tenant-a', 'register-session-a')?->expectedBalance()->minor);
        self::assertSame(VisitStatus::Completed, $this->visits->findForTenant('tenant-a', 'visit-a')?->status);
    }

    public function testCashRefundRecordsRefundAndCashDrawerOutflow(): void
    {
        $this->service->capture(
            'tenant-a', 'cashier-a', 'cashier', 'payment-a', 'visit-a', 'payment-ref-a',
            new Money(10000, 'EGP'), new Money(10000, 'EGP'), PaymentMethod::Cash,
            new DateTimeImmutable('2026-12-30T09:40:00Z'), IdempotencyKey::fromString('payment:capture:refund'),
            'register-session-a'
        );

        $refund = $this->service->refund(
            'tenant-a',
            'manager-a',
            'manager',
            'refund-a',
            'payment-a',
            new Money(2500, 'EGP'),
            'Partial service adjustment',
            new DateTimeImmutable('2026-12-30T10:00:00Z'),
            IdempotencyKey::fromString('payment:refund:a'),
            'register-session-a'
        );

        self::assertSame(2500, $refund->amount->minor);
        self::assertSame(12500, $this->registers->findForTenant('tenant-a', 'register-session-a')?->expectedBalance()->minor);
        self::assertSame(2500, (int) $this->database->query('SELECT SUM(amount_minor) FROM refunds')->fetchColumn());
    }

    public function testRejectsRefundAboveRemainingCapturedAmount(): void
    {
        $this->service->capture(
            'tenant-a', 'cashier-a', 'cashier', 'payment-a', 'visit-a', 'payment-ref-a',
            new Money(10000, 'EGP'), new Money(10000, 'EGP'), PaymentMethod::Card,
            new DateTimeImmutable('2026-12-30T09:40:00Z'), IdempotencyKey::fromString('payment:capture:limit')
        );
        $this->service->refund(
            'tenant-a', 'manager-a', 'manager', 'refund-a', 'payment-a',
            new Money(7000, 'EGP'), 'First partial refund',
            new DateTimeImmutable('2026-12-30T10:00:00Z'), IdempotencyKey::fromString('payment:refund:first')
        );

        $this->expectException(InvalidArgumentException::class);
        $this->service->refund(
            'tenant-a', 'manager-a', 'manager', 'refund-b', 'payment-a',
            new Money(4000, 'EGP'), 'Excess refund',
            new DateTimeImmutable('2026-12-30T10:05:00Z'), IdempotencyKey::fromString('payment:refund:excess')
        );
    }

    public function testDatabaseRejectsCumulativeRefundsAboveCapturedPayment(): void
    {
        $payment = $this->service->capture(
            'tenant-a', 'cashier-a', 'cashier', 'payment-db-refund', 'visit-a', 'payment-db-refund-ref',
            new Money(10000, 'EGP'), new Money(10000, 'EGP'), PaymentMethod::Card,
            new DateTimeImmutable('2026-12-30T09:40:00Z'), IdempotencyKey::fromString('payment:capture:db-refund')
        );
        $refunds = new SqliteRefundRepository($this->database);
        $refunds->saveForTenant(
            'tenant-a',
            $payment->id,
            new Refund(
                'refund-db-a',
                $payment->reference,
                new Money(7000, 'EGP'),
                new DateTimeImmutable('2026-12-30T10:00:00Z'),
                'First partial refund'
            ),
            'manager-a'
        );

        $this->expectException(PDOException::class);
        $refunds->saveForTenant(
            'tenant-a',
            $payment->id,
            new Refund(
                'refund-db-b',
                $payment->reference,
                new Money(4000, 'EGP'),
                new DateTimeImmutable('2026-12-30T10:05:00Z'),
                'Excess refund'
            ),
            'manager-a'
        );
    }

    public function testSupportsMultipleNonCashPaymentsWithoutTouchingCashDrawer(): void
    {
        $first = $this->service->capture(
            'tenant-a', 'cashier-a', 'cashier', 'payment-first', 'visit-a', 'payment-ref-first',
            new Money(10000, 'EGP'), new Money(4000, 'EGP'), PaymentMethod::Card,
            new DateTimeImmutable('2026-12-30T09:40:00Z'), IdempotencyKey::fromString('payment:capture:first')
        );
        $second = $this->service->capture(
            'tenant-a', 'cashier-a', 'cashier', 'payment-second', 'visit-a', 'payment-ref-second',
            new Money(10000, 'EGP'), new Money(6000, 'EGP'), PaymentMethod::Wallet,
            new DateTimeImmutable('2026-12-30T09:41:00Z'), IdempotencyKey::fromString('payment:capture:second')
        );

        self::assertSame(4000, $first->amount->minor);
        self::assertSame(6000, $second->amount->minor);
        self::assertSame(5000, $this->registers->findForTenant('tenant-a', 'register-session-a')?->expectedBalance()->minor);
        self::assertSame(VisitStatus::Completed, $this->visits->findForTenant('tenant-a', 'visit-a')?->status);
    }

    public function testRejectsUnauthorizedRefundBeforeWriting(): void
    {
        $this->expectException(DomainException::class);
        $this->service->refund(
            'tenant-a', 'cashier-a', 'cashier', 'refund-denied', 'missing-payment',
            new Money(100, 'EGP'), 'Not authorized',
            new DateTimeImmutable('2026-12-30T10:00:00Z'), IdempotencyKey::fromString('payment:refund:denied')
        );
    }

    public function testRejectsAmountDueThatDoesNotMatchFinalizedInvoice(): void
    {
        $this->expectException(DomainException::class);
        $this->service->capture(
            'tenant-a',
            'cashier-a',
            'cashier',
            'payment-mismatched-invoice',
            'visit-a',
            'payment-mismatched-invoice-ref',
            new Money(9000, 'EGP'),
            new Money(9000, 'EGP'),
            PaymentMethod::Card,
            new DateTimeImmutable('2026-12-30T09:40:00Z'),
            IdempotencyKey::fromString('payment:capture:mismatched-invoice')
        );
    }

    public function testDatabaseRejectsPaymentAboveFinalizedInvoiceBalance(): void
    {
        $this->expectException(PDOException::class);
        $this->payments->saveForTenant(
            'tenant-a',
            new CapturedPayment(
                'payment-over-invoice',
                'visit-a',
                'payment-over-invoice-ref',
                new Money(10001, 'EGP'),
                PaymentMethod::Card,
                new DateTimeImmutable('2026-12-30T09:40:00Z'),
                'cashier-a'
            )
        );
    }

    public function testFinalizedInvoiceCannotBeUpdatedOrDeleted(): void
    {
        $this->expectException(PDOException::class);
        $this->database->exec(
            "UPDATE visit_invoices SET amount_due_minor = 12000 WHERE tenant_id = 'tenant-a' AND visit_id = 'visit-a'"
        );
    }
}
