<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Tests\Application;

use BridgeWork\FlowCore\Adapters\Pdo\PdoTransactionManager;
use BridgeWork\FlowCore\Adapters\Sqlite\SqliteAuditWriter;
use BridgeWork\FlowCore\Adapters\Sqlite\SqliteBookingRepository;
use BridgeWork\FlowCore\Adapters\Sqlite\SqliteCashRegisterSessionRepository;
use BridgeWork\FlowCore\Adapters\Sqlite\SqliteIdempotencyStore;
use BridgeWork\FlowCore\Application\RegisterSessionService;
use BridgeWork\FlowCore\Authorization\CapabilityPolicy;
use BridgeWork\FlowCore\Cashier\CashMovementType;
use BridgeWork\FlowCore\Shared\IdempotencyKey;
use BridgeWork\FlowCore\Shared\Money;
use DateTimeImmutable;
use DomainException;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class RegisterSessionServiceTest extends TestCase
{
    private PDO $database;
    private RegisterSessionService $service;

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
        $this->service = new RegisterSessionService(
            new SqliteCashRegisterSessionRepository($this->database, $transactions),
            new SqliteIdempotencyStore($this->database, $transactions),
            new SqliteAuditWriter($this->database),
            new CapabilityPolicy([
                'manager' => ['register.open', 'register.movement.record', 'register.close'],
                'cashier' => ['register.movement.record'],
            ])
        );
    }

    public function testRunsRegisterLifecycleAndWritesAuditEvents(): void
    {
        $openedAt = new DateTimeImmutable('2026-12-30T08:00:00Z');
        $opened = $this->service->open(
            'tenant-a',
            'manager-a',
            'manager',
            'session-a',
            'register-a',
            new Money(10000, 'EGP'),
            $openedAt,
            IdempotencyKey::fromString('open:session-a')
        );

        $recorded = $this->service->recordMovement(
            'tenant-a',
            'cashier-a',
            'cashier',
            'session-a',
            CashMovementType::CashSale,
            new Money(2500, 'EGP'),
            'sale-a',
            new DateTimeImmutable('2026-12-30T09:00:00Z'),
            IdempotencyKey::fromString('movement:sale-a')
        );

        $closed = $this->service->close(
            'tenant-a',
            'manager-a',
            'manager',
            'session-a',
            new Money(12500, 'EGP'),
            new DateTimeImmutable('2026-12-30T18:00:00Z'),
            IdempotencyKey::fromString('close:session-a')
        );

        self::assertSame('session-a', $opened->id);
        self::assertSame(12500, $recorded->expectedBalance()->minor);
        self::assertFalse($closed->isOpen());
        self::assertSame(0, $closed->closeout?->variance->minor);
        self::assertSame(3, (int) $this->database->query('SELECT COUNT(*) FROM audit_events')->fetchColumn());
    }

    public function testRepeatedOpenRequestDoesNotCreateDuplicateSessionOrAuditEvent(): void
    {
        $key = IdempotencyKey::fromString('open:retry-session');
        $time = new DateTimeImmutable('2026-12-30T08:00:00Z');

        $first = $this->service->open(
            'tenant-a',
            'manager-a',
            'manager',
            'session-retry',
            'register-a',
            new Money(10000, 'EGP'),
            $time,
            $key
        );
        $retry = $this->service->open(
            'tenant-a',
            'manager-a',
            'manager',
            'session-retry',
            'register-a',
            new Money(10000, 'EGP'),
            $time,
            $key
        );

        self::assertSame($first->id, $retry->id);
        self::assertSame(1, (int) $this->database->query('SELECT COUNT(*) FROM register_sessions')->fetchColumn());
        self::assertSame(1, (int) $this->database->query('SELECT COUNT(*) FROM audit_events')->fetchColumn());
    }

    public function testRejectsUnauthorizedRoleBeforeWriting(): void
    {
        $this->expectException(DomainException::class);
        $this->service->open(
            'tenant-a',
            'cashier-a',
            'cashier',
            'session-denied',
            'register-a',
            new Money(10000, 'EGP'),
            new DateTimeImmutable('2026-12-30T08:00:00Z'),
            IdempotencyKey::fromString('open:denied')
        );
    }

    public function testTenantCannotRecordMovementAgainstAnotherTenantSession(): void
    {
        $this->service->open(
            'tenant-a',
            'manager-a',
            'manager',
            'session-a',
            'register-a',
            new Money(10000, 'EGP'),
            new DateTimeImmutable('2026-12-30T08:00:00Z'),
            IdempotencyKey::fromString('open:tenant-check')
        );

        $this->expectException(DomainException::class);
        $this->service->recordMovement(
            'tenant-b',
            'cashier-b',
            'cashier',
            'session-a',
            CashMovementType::CashSale,
            new Money(2500, 'EGP'),
            'sale-cross-tenant',
            new DateTimeImmutable('2026-12-30T09:00:00Z'),
            IdempotencyKey::fromString('movement:tenant-check')
        );
    }
}
