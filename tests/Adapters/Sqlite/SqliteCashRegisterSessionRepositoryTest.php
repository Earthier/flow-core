<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Tests\Adapters\Sqlite;

use BridgeWork\FlowCore\Adapters\Pdo\ConcurrencyException;
use BridgeWork\FlowCore\Adapters\Pdo\PdoTransactionManager;
use BridgeWork\FlowCore\Adapters\Sqlite\SqliteCashRegisterSessionRepository;
use BridgeWork\FlowCore\Cashier\CashMovementType;
use BridgeWork\FlowCore\Cashier\CashRegisterMovement;
use BridgeWork\FlowCore\Cashier\CashRegisterSession;
use BridgeWork\FlowCore\Shared\Money;
use DateTimeImmutable;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SqliteCashRegisterSessionRepositoryTest extends TestCase
{
    private PDO $database;
    private SqliteCashRegisterSessionRepository $sessions;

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
        $transactions = new PdoTransactionManager($this->database);
        $this->sessions = new SqliteCashRegisterSessionRepository($this->database, $transactions);
    }

    public function testPersistsAndHydratesOpenSessionAndMovements(): void
    {
        $session = CashRegisterSession::open(
            'session-a',
            'register-a',
            'manager-a',
            new DateTimeImmutable('2026-12-30T08:00:00.123456+02:00'),
            new Money(10000, 'EGP')
        );
        $session = $session->record(new CashRegisterMovement(
            CashMovementType::CashSale,
            new Money(2500, 'EGP'),
            'sale-001',
            new DateTimeImmutable('2026-12-30T09:00:00.654321+02:00'),
            'cashier-a'
        ));
        $saved = $this->sessions->saveForTenant('tenant-a', $session);
        $loaded = $this->sessions->findForTenant('tenant-a', 'session-a');

        self::assertNotNull($loaded);
        self::assertSame(1, $saved->version);
        self::assertSame('register-a', $loaded->registerId);
        self::assertSame(1, $loaded->version);
        self::assertSame(1, count($loaded->movements));
        self::assertSame(12500, $loaded->expectedBalance()->minor);
        self::assertSame('654321', $loaded->movements[0]->occurredAt?->format('u'));
        self::assertSame('cashier-a', $loaded->movements[0]->actorId);
    }

    public function testPersistsCloseoutAndIncrementsOptimisticVersion(): void
    {
        $session = CashRegisterSession::open(
            'session-a',
            'register-a',
            'manager-a',
            new DateTimeImmutable('2026-12-30T08:00:00Z'),
            new Money(10000, 'EGP')
        );
        $session = $this->sessions->saveForTenant('tenant-a', $session);
        $closed = $session->close(
            new Money(10000, 'EGP'),
            new DateTimeImmutable('2026-12-30T18:00:00Z'),
            'manager-b'
        );
        $saved = $this->sessions->saveForTenant('tenant-a', $closed);
        $loaded = $this->sessions->findForTenant('tenant-a', 'session-a');

        self::assertSame(2, $saved->version);
        self::assertNotNull($loaded);
        self::assertFalse($loaded->isOpen());
        self::assertSame(2, $loaded->version);
        self::assertSame('manager-b', $loaded->closeout?->closedBy);
        self::assertSame(0, $loaded->closeout?->variance->minor);
    }

    public function testRejectsStaleConcurrentUpdate(): void
    {
        $session = CashRegisterSession::open(
            'session-a',
            'register-a',
            'manager-a',
            new DateTimeImmutable('2026-12-30T08:00:00Z'),
            new Money(10000, 'EGP')
        );
        $firstCopy = $this->sessions->saveForTenant('tenant-a', $session);
        $staleCopy = $this->sessions->findForTenant('tenant-a', 'session-a');
        self::assertNotNull($staleCopy);

        $this->sessions->saveForTenant(
            'tenant-a',
            $firstCopy->close(new Money(10000, 'EGP'), new DateTimeImmutable('2026-12-30T18:00:00Z'), 'manager-b')
        );

        $this->expectException(ConcurrencyException::class);
        $this->sessions->saveForTenant(
            'tenant-a',
            $staleCopy->close(new Money(9000, 'EGP'), new DateTimeImmutable('2026-12-30T18:00:00Z'), 'manager-c')
        );
    }

    public function testFindsOpenSessionWithinTenantOnly(): void
    {
        $session = CashRegisterSession::open(
            'session-a',
            'register-a',
            'manager-a',
            new DateTimeImmutable('2026-12-30T08:00:00Z'),
            new Money(10000, 'EGP')
        );
        $this->sessions->saveForTenant('tenant-a', $session);

        self::assertSame('session-a', $this->sessions->findOpenForRegister('tenant-a', 'register-a')?->id);
        self::assertNull($this->sessions->findOpenForRegister('tenant-b', 'register-a'));
        self::assertNull($this->sessions->findForTenant('tenant-b', 'session-a'));
    }

    public function testDatabasePreventsTwoOpenSessionsForSameRegister(): void
    {
        $first = CashRegisterSession::open(
            'session-a',
            'register-a',
            'manager-a',
            new DateTimeImmutable('2026-12-30T08:00:00Z'),
            new Money(10000, 'EGP')
        );
        $second = CashRegisterSession::open(
            'session-b',
            'register-a',
            'manager-b',
            new DateTimeImmutable('2026-12-30T08:05:00Z'),
            new Money(10000, 'EGP')
        );
        $this->sessions->saveForTenant('tenant-a', $first);

        $this->expectException(PDOException::class);
        $this->sessions->saveForTenant('tenant-a', $second);
    }

    public function testPersistsSignedAdjustmentAndReloadsExpectedBalance(): void
    {
        $session = CashRegisterSession::open(
            'session-adjustment',
            'register-adjustment',
            'manager-a',
            new DateTimeImmutable('2026-12-30T08:00:00Z'),
            new Money(10000, 'EGP')
        );
        $session = $session->record(CashRegisterMovement::adjustment(
            new Money(-250, 'EGP'),
            'adjustment-001',
            new DateTimeImmutable('2026-12-30T09:00:00Z'),
            'manager-a'
        ));
        $this->sessions->saveForTenant('tenant-a', $session);

        $loaded = $this->sessions->findForTenant('tenant-a', 'session-adjustment');
        self::assertNotNull($loaded);
        self::assertSame(9750, $loaded->expectedBalance()->minor);
        self::assertSame(-250, $loaded->movements[0]->amount->minor);
    }

    public function testAppendsMovementToPreviouslySavedSession(): void
    {
        $session = CashRegisterSession::open(
            'session-append',
            'register-append',
            'manager-a',
            new DateTimeImmutable('2026-12-30T08:00:00Z'),
            new Money(10000, 'EGP')
        );
        $session = $this->sessions->saveForTenant('tenant-a', $session);
        $session = $session->record(new CashRegisterMovement(
            CashMovementType::CashSale,
            new Money(1000, 'EGP'),
            'sale-append',
            new DateTimeImmutable('2026-12-30T09:00:00Z'),
            'cashier-a'
        ));
        $saved = $this->sessions->saveForTenant('tenant-a', $session);

        self::assertSame(2, $saved->version);
        self::assertSame(11000, $this->sessions->findForTenant('tenant-a', 'session-append')?->expectedBalance()->minor);
    }

    public function testRejectsMovementWithoutActorOrTimestampAndRollsBackSessionSave(): void
    {
        $session = CashRegisterSession::open(
            'session-a',
            'register-a',
            'manager-a',
            new DateTimeImmutable('2026-12-30T08:00:00Z'),
            new Money(10000, 'EGP')
        )->record(new CashRegisterMovement(
            CashMovementType::CashSale,
            new Money(2500, 'EGP'),
            'sale-001'
        ));

        try {
            $this->sessions->saveForTenant('tenant-a', $session);
            self::fail('Expected persistence to reject movement without actor metadata.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('actor ID', $exception->getMessage());
        }
        self::assertSame(0, (int) $this->database->query('SELECT COUNT(*) FROM register_sessions')->fetchColumn());
        self::assertSame(0, (int) $this->database->query('SELECT COUNT(*) FROM register_movements')->fetchColumn());
    }

    public function testRejectsUseOfDifferentTransactionConnection(): void
    {
        $other = new PDO('sqlite::memory:');
        $this->expectException(RuntimeException::class);
        new SqliteCashRegisterSessionRepository($this->database, new PdoTransactionManager($other));
    }
}
