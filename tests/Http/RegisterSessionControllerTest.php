<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Tests\Http;

use BridgeWork\FlowCore\Adapters\Pdo\PdoTransactionManager;
use BridgeWork\FlowCore\Adapters\Sqlite\SqliteAuditWriter;
use BridgeWork\FlowCore\Adapters\Sqlite\SqliteCashRegisterSessionRepository;
use BridgeWork\FlowCore\Adapters\Sqlite\SqliteIdempotencyStore;
use BridgeWork\FlowCore\Application\RegisterSessionService;
use BridgeWork\FlowCore\Authorization\CapabilityPolicy;
use BridgeWork\FlowCore\Http\HttpRequest;
use BridgeWork\FlowCore\Http\RegisterSessionController;
use BridgeWork\FlowCore\Identity\TenantContext;
use DateTimeImmutable;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class RegisterSessionControllerTest extends TestCase
{
    private PDO $db;
    private RegisterSessionController $controller;
    private TenantContext $manager;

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

        $transactions = new PdoTransactionManager($this->db);
        $service = new RegisterSessionService(
            new SqliteCashRegisterSessionRepository($this->db, $transactions),
            new SqliteIdempotencyStore($this->db, $transactions),
            new SqliteAuditWriter($this->db),
            new CapabilityPolicy([
                'manager' => ['register.open', 'register.movement.record', 'register.close'],
                'cashier' => ['register.movement.record', 'register.close'],
            ]),
        );
        $this->controller = new RegisterSessionController($service);
        $this->manager = new TenantContext('tenant-a', 'manager-a', 'manager');
    }

    public function testOpenMovementAndCloseCommandsAreIdempotentAndReturnCloseout(): void
    {
        $openPayload = [
            'session_id' => 'session-a',
            'register_id' => 'front-desk',
            'opening_float_minor' => 1000,
            'currency' => 'EGP',
            'opened_at' => '2026-12-30T09:00:00+02:00',
        ];
        $opened = $this->request('POST', '/api/v1/register-sessions', $openPayload, 'register:open:a');
        $retry = $this->request('POST', '/api/v1/register-sessions', $openPayload, 'register:open:a');
        self::assertSame(201, $opened->status);
        self::assertSame(201, $retry->status);
        self::assertSame('session-a', $this->decode($opened)['register_session']['id']);

        $sale = $this->request('POST', '/api/v1/register-sessions/session-a/movements', [
            'type' => 'cash_sale',
            'amount_minor' => 500,
            'currency' => 'EGP',
            'reference' => 'sale-1',
            'occurred_at' => '2026-12-30T09:30:00+02:00',
        ], 'register:sale:a');
        self::assertSame(200, $sale->status);
        self::assertSame(1500, $this->decode($sale)['register_session']['expected_balance_minor']);

        $adjustment = $this->request('POST', '/api/v1/register-sessions/session-a/movements', [
            'type' => 'adjustment',
            'amount_minor' => -50,
            'currency' => 'EGP',
            'reference' => 'adjustment-1',
            'occurred_at' => '2026-12-30T09:40:00+02:00',
        ], 'register:adjustment:a');
        self::assertSame(200, $adjustment->status);
        self::assertSame(1450, $this->decode($adjustment)['register_session']['expected_balance_minor']);

        $closed = $this->request('POST', '/api/v1/register-sessions/session-a/close', [
            'counted_balance_minor' => 1440,
            'currency' => 'EGP',
            'closed_at' => '2026-12-30T18:00:00+02:00',
        ], 'register:close:a');
        self::assertSame(200, $closed->status);
        self::assertFalse($this->decode($closed)['register_session']['is_open']);
        self::assertSame(-10, $this->decode($closed)['register_session']['closeout']['variance_minor']);
        self::assertSame(4, (int) $this->db->query('SELECT COUNT(*) FROM audit_events')->fetchColumn());
    }

    public function testDuplicateMovementReferenceAndSecondOpenSessionAreConflicts(): void
    {
        $opened = $this->request('POST', '/api/v1/register-sessions', [
            'session_id' => 'session-b',
            'register_id' => 'front-desk',
            'opening_float_minor' => 0,
            'currency' => 'EGP',
            'opened_at' => '2026-12-30T09:00:00+02:00',
        ], 'register:open:b');
        self::assertSame(201, $opened->status);

        $secondOpen = $this->request('POST', '/api/v1/register-sessions', [
            'session_id' => 'session-c',
            'register_id' => 'front-desk',
            'opening_float_minor' => 0,
            'currency' => 'EGP',
            'opened_at' => '2026-12-30T09:05:00+02:00',
        ], 'register:open:c');
        self::assertSame(409, $secondOpen->status);

        $movement = [
            'type' => 'cash_sale',
            'amount_minor' => 100,
            'currency' => 'EGP',
            'reference' => 'sale-duplicate',
            'occurred_at' => '2026-12-30T09:10:00+02:00',
        ];
        self::assertSame(200, $this->request('POST', '/api/v1/register-sessions/session-b/movements', $movement, 'register:movement:b1')->status);
        self::assertSame(409, $this->request('POST', '/api/v1/register-sessions/session-b/movements', $movement, 'register:movement:b2')->status);
    }

    public function testMissingKeyUnauthorizedAndInvalidMovementAreRejected(): void
    {
        $missingKey = $this->request('POST', '/api/v1/register-sessions', [
            'session_id' => 'no-key',
            'register_id' => 'front-desk',
            'opening_float_minor' => 0,
            'currency' => 'EGP',
            'opened_at' => '2026-12-30T09:00:00+02:00',
        ], null);
        self::assertSame(400, $missingKey->status);

        $guest = new TenantContext('tenant-a', 'guest-a', 'guest');
        $denied = $this->controller->handle(
            new HttpRequest('POST', '/api/v1/register-sessions', ['Idempotency-Key' => 'register:denied'], json_encode([
                'session_id' => 'denied',
                'register_id' => 'front-desk',
                'opening_float_minor' => 0,
                'currency' => 'EGP',
                'opened_at' => '2026-12-30T09:00:00+02:00',
            ], JSON_THROW_ON_ERROR),),
            $guest,
        );
        self::assertSame(403, $denied->status);

        $invalid = $this->request('POST', '/api/v1/register-sessions/session-invalid/movements', [
            'type' => 'not-a-movement',
            'amount_minor' => 100,
            'currency' => 'EGP',
            'reference' => 'bad',
            'occurred_at' => '2026-12-30T09:00:00+02:00',
        ], 'register:invalid');
        self::assertSame(422, $invalid->status);
    }

    /** @param array<string, mixed> $payload */
    private function request(string $method, string $path, array $payload, ?string $key): \BridgeWork\FlowCore\Http\HttpResponse
    {
        $headers = $key === null ? [] : ['Idempotency-Key' => $key];

        return $this->controller->handle(
            new HttpRequest($method, $path, $headers, json_encode($payload, JSON_THROW_ON_ERROR)),
            $this->manager,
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
