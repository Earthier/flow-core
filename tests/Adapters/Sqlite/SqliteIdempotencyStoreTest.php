<?php

declare(strict_types=1);

namespace BridgeWork\\FlowCore\\Tests\\Adapters\\Sqlite;

use BridgeWork\\FlowCore\\Adapters\\Pdo\\PdoTransactionManager;
use BridgeWork\\FlowCore\\Adapters\\Sqlite\\SqliteIdempotencyStore;
use BridgeWork\\FlowCore\\Shared\\IdempotencyKey;
use DateTimeImmutable;
use DomainException;
use PDO;
use PHPUnit\\Framework\\TestCase;
use RuntimeException;

final class SqliteIdempotencyStoreTest extends TestCase
{
    private PDO $database;
    private SqliteIdempotencyStore $store;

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
        $this->store = new SqliteIdempotencyStore($this->database, new PdoTransactionManager($this->database));
    }

    public function testExecutesOnlyOnceAndReturnsStoredJsonResultOnRetry(): void
    {
        $calls = 0;
        $key = IdempotencyKey::fromString('booking:create:001');

        $first = $this->store->execute('tenant-a', $key, 'hash-a', function () use (&$calls): array {
            ++$calls;
            return ['appointment_id' => 'booking-a', 'accepted' => true];
        });
        $second = $this->store->execute('tenant-a', $key, 'hash-a', function () use (&$calls): array {
            ++$calls;
            return ['appointment_id' => 'unexpected'];
        });

        self::assertSame(['appointment_id' => 'booking-a', 'accepted' => true], $first);
        self::assertSame($first, $second);
        self::assertSame(1, $calls);
    }

    public function testRejectsKeyReuseWithDifferentRequestHash(): void
    {
        $key = IdempotencyKey::fromString('booking:create:002');
        $this->store->execute('tenant-a', $key, 'hash-a', static fn (): array => ['ok' => true]);

        $this->expectException(DomainException::class);
        $this->store->execute('tenant-a', $key, 'hash-b', static fn (): array => ['ok' => false]);
    }

    public function testFailedOperationRollsBackClaimAndCanBeRetried(): void
    {
        $key = IdempotencyKey::fromString('booking:create:003');

        try {
            $this->store->execute('tenant-a', $key, 'hash-a', static function (): never {
                throw new RuntimeException('temporary failure');
            });
            self::fail('Expected operation failure.');
        } catch (RuntimeException $exception) {
            self::assertSame('temporary failure', $exception->getMessage());
        }

        $result = $this->store->execute('tenant-a', $key, 'hash-a', static fn (): array => ['retried' => true]);
        self::assertSame(['retried' => true], $result);
    }

    public function testKeysAreScopedByTenant(): void
    {
        $key = IdempotencyKey::fromString('booking:create:004');
        $first = $this->store->execute('tenant-a', $key, 'hash-a', static fn (): array => ['tenant' => 'a']);
        $second = $this->store->execute('tenant-b', $key, 'hash-a', static fn (): array => ['tenant' => 'b']);

        self::assertSame(['tenant' => 'a'], $first);
        self::assertSame(['tenant' => 'b'], $second);
    }
}
