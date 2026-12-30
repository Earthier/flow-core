<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Tests\Http;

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
use BridgeWork\FlowCore\Cashier\PaymentMethod;
use BridgeWork\FlowCore\Cashier\VisitInvoice;
use BridgeWork\FlowCore\Http\HttpRequest;
use BridgeWork\FlowCore\Http\PaymentController;
use BridgeWork\FlowCore\Identity\TenantContext;
use BridgeWork\FlowCore\Shared\Money;
use BridgeWork\FlowCore\Visit\Visit;
use BridgeWork\FlowCore\Visit\VisitStatus;
use DateTimeImmutable;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class PaymentControllerTest extends TestCase
{
    private PDO $db;
    private PaymentController $controller;
    private SqlitePaymentRepository $payments;
    private SqliteCashRegisterSessionRepository $registers;
    private TenantContext $manager;
    private TenantContext $cashier;

    protected function setUp(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('PDO SQLite driver is not installed.');
        }

        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $migrationPaths = glob(dirname(__DIR__, 2) . '/adapters/sqlite/migrations/*.sql') ?: [];
        sort($migrationPaths, SORT_STRING);
        if ($migrationPaths === []) throw new RuntimeException('Could not find SQLite migrations.');
        foreach ($migrationPaths as $migrationPath) {
            $migration = file_get_contents($migrationPath);
            if ($migration === false) throw new RuntimeException('Could not read ' . basename($migrationPath));
            $this->db->exec($migration);
        }
        $this->db->exec("INSERT INTO tenants(id, created_at) VALUES('tenant-a', 1), ('tenant-b', 1)");

        $transactions = new PdoTransactionManager($this->db);
        $this->payments = new SqlitePaymentRepository($this->db);
        $invoices = new SqliteVisitInvoiceRepository($this->db);
        $visits = new SqliteVisitRepository($this->db);
        $this->registers = new SqliteCashRegisterSessionRepository($this->db, $transactions);
        $service = new PaymentService(
            $this->payments,
            $invoices,
            new SqliteRefundRepository($this->db),
            $visits,
            $this->registers,
            new SqliteIdempotencyStore($this->db, $transactions),
            new SqliteAuditWriter($this->db),
            new CapabilityPolicy([
                'manager' => ['payment.capture', 'payment.refund'],
                'cashier' => ['payment.capture'],
            ]),
        );
        $this->controller = new PaymentController($service, $invoices);
        $this->manager = new TenantContext('tenant-a', 'manager-a', 'manager');
        $this->cashier = new TenantContext('tenant-a', 'cashier-a', 'cashier');

        $appointment = new Appointment(
            'appointment-a',
            'customer-a',
            'service-a',
            'staff-a',
            new TimeRange(new DateTimeImmutable('2026-12-30T09:00:00Z'), new DateTimeImmutable('2026-12-30T09:30:00Z')),
            new Money(10000, 'EGP'),
            BookingStatus::CheckedIn,
        );
        (new SqliteBookingRepository($this->db))->saveForTenant('tenant-a', $appointment);
        $visit = Visit::fromAppointment('visit-a', $appointment, new DateTimeImmutable('2026-12-30T09:00:00Z'))
            ->transitionTo(VisitStatus::InService, new DateTimeImmutable('2026-12-30T09:05:00Z'))
            ->transitionTo(VisitStatus::ServiceCompleted, new DateTimeImmutable('2026-12-30T09:35:00Z'));
        $visits->saveForTenant('tenant-a', $visit);
        $invoices->saveForTenant('tenant-a', new VisitInvoice('visit-a', new Money(10000, 'EGP'), new DateTimeImmutable('2026-12-30T09:36:00Z')));
        $this->registers->saveForTenant('tenant-a', CashRegisterSession::open(
            'register-session-a',
            'register-a',
            'manager-a',
            new DateTimeImmutable('2026-12-30T08:00:00Z'),
            new Money(5000, 'EGP'),
        ));
    }

    public function testCashCaptureIsIdempotentAndUsesFinalizedInvoiceAmount(): void
    {
        $payload = [
            'payment_id' => 'payment-a',
            'visit_id' => 'visit-a',
            'payment_reference' => 'provider-ref-a',
            'amount_paid_minor' => 12000,
            'currency' => 'EGP',
            'method' => 'cash',
            'captured_at' => '2026-12-30T09:40:00Z',
            'register_session_id' => 'register-session-a',
        ];
        $first = $this->request('POST', '/api/v1/payments/capture', $payload, $this->cashier, 'payment:capture:a');
        $retry = $this->request('POST', '/api/v1/payments/capture', $payload, $this->cashier, 'payment:capture:a');

        self::assertSame(201, $first->status);
        self::assertSame(201, $retry->status);
        self::assertSame(10000, $this->decode($first)['payment']['amount_minor']);
        self::assertSame(2000, $this->decode($first)['payment']['change_minor']);
        self::assertCount(1, $this->payments->findForVisit('tenant-a', 'visit-a'));
        self::assertSame(15000, $this->registers->findForTenant('tenant-a', 'register-session-a')?->expectedBalance()->minor);
    }

    public function testCashRefundRecordsRefundAndCashDrawerOutflow(): void
    {
        $this->request('POST', '/api/v1/payments/capture', [
            'payment_id' => 'payment-b',
            'visit_id' => 'visit-a',
            'payment_reference' => 'provider-ref-b',
            'amount_paid_minor' => 10000,
            'currency' => 'EGP',
            'method' => 'cash',
            'captured_at' => '2026-12-30T09:40:00Z',
            'register_session_id' => 'register-session-a',
        ], $this->cashier, 'payment:capture:b');

        $refund = $this->request('POST', '/api/v1/payments/payment-b/refunds', [
            'refund_id' => 'refund-b',
            'amount_minor' => 2500,
            'currency' => 'EGP',
            'reason' => 'Partial service adjustment',
            'refunded_at' => '2026-12-30T10:00:00Z',
            'register_session_id' => 'register-session-a',
        ], $this->manager, 'payment:refund:b');

        self::assertSame(201, $refund->status);
        self::assertSame(2500, $this->decode($refund)['refund']['amount_minor']);
        self::assertSame(12500, (int) $this->db->query("SELECT expected_balance_minor FROM register_sessions WHERE id='register-session-a'")->fetchColumn());
    }

    public function testAuthorizationMissingInvoiceAndMissingIdempotencyAreRejected(): void
    {
        $guest = new TenantContext('tenant-a', 'guest-a', 'guest');
        $denied = $this->request('POST', '/api/v1/payments/capture', [
            'payment_id' => 'denied',
            'visit_id' => 'visit-a',
            'payment_reference' => 'denied-ref',
            'amount_paid_minor' => 10000,
            'currency' => 'EGP',
            'method' => 'card',
            'captured_at' => '2026-12-30T09:40:00Z',
        ], $guest, 'payment:denied');
        self::assertSame(403, $denied->status);

        $missingInvoice = $this->request('POST', '/api/v1/payments/capture', [
            'payment_id' => 'missing-invoice',
            'visit_id' => 'unknown-visit',
            'payment_reference' => 'missing-ref',
            'amount_paid_minor' => 10000,
            'currency' => 'EGP',
            'method' => 'card',
            'captured_at' => '2026-12-30T09:40:00Z',
        ], $this->manager, 'payment:missing-invoice');
        self::assertSame(409, $missingInvoice->status);

        $missingKey = $this->request('POST', '/api/v1/payments/capture', [
            'payment_id' => 'missing-key',
            'visit_id' => 'visit-a',
            'payment_reference' => 'missing-key-ref',
            'amount_paid_minor' => 10000,
            'currency' => 'EGP',
            'method' => 'card',
            'captured_at' => '2026-12-30T09:40:00Z',
        ], $this->manager, null);
        self::assertSame(400, $missingKey->status);
    }

    /** @param array<string, mixed> $payload */
    private function request(
        string $method,
        string $path,
        array $payload,
        TenantContext $context,
        ?string $key,
    ): \BridgeWork\FlowCore\Http\HttpResponse {
        $headers = $key === null ? [] : ['Idempotency-Key' => $key];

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
