<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Tests\Adapters\Sqlite;

use BridgeWork\FlowCore\Adapters\Sqlite\SqliteLoginRateLimiter;
use DateTimeImmutable;
use DomainException;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SqliteLoginRateLimiterTest extends TestCase
{
    private PDO $database;
    private SqliteLoginRateLimiter $limiter;
    private DateTimeImmutable $now;

    protected function setUp(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('PDO SQLite driver is not installed.');
        }
        $this->database = new PDO('sqlite::memory:');
        $this->database->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $migration = file_get_contents(dirname(__DIR__, 3) . '/adapters/sqlite/migrations/004_login_rate_limits.sql');
        if ($migration === false) {
            throw new RuntimeException('Could not read login rate-limit migration.');
        }
        $this->database->exec($migration);
        $this->limiter = new SqliteLoginRateLimiter($this->database, 3, 60, 30);
        $this->now = new DateTimeImmutable('2026-12-30T10:00:00Z');
    }

    public function testBlocksAfterConfiguredFailuresAndReportsRetryDelay(): void
    {
        for ($i = 0; $i < 3; ++$i) {
            self::assertTrue($this->limiter->isAllowed('trusted-client', 'owner@example.com', $this->now));
            $this->limiter->recordFailure('trusted-client', 'owner@example.com', $this->now);
        }

        self::assertFalse($this->limiter->isAllowed('trusted-client', 'owner@example.com', $this->now));
        self::assertSame(30, $this->limiter->retryAfterSeconds('trusted-client', 'owner@example.com', $this->now));
        self::assertTrue($this->limiter->isAllowed('trusted-client', 'owner@example.com', $this->now->modify('+30 seconds')));
    }

    public function testSuccessfulAuthenticationClearsFailureState(): void
    {
        $this->limiter->recordFailure('trusted-client', 'owner@example.com', $this->now);
        $this->limiter->recordFailure('trusted-client', 'owner@example.com', $this->now);
        $this->limiter->recordSuccess('trusted-client', 'owner@example.com', $this->now);
        self::assertTrue($this->limiter->isAllowed('trusted-client', 'owner@example.com', $this->now));
        self::assertSame(0, (int) $this->database->query('SELECT COUNT(*) FROM login_rate_limits')->fetchColumn());
    }

    public function testClientAndEmailPairsHaveIndependentLimits(): void
    {
        for ($i = 0; $i < 3; ++$i) {
            $this->limiter->recordFailure('trusted-client', 'owner@example.com', $this->now);
        }
        self::assertFalse($this->limiter->isAllowed('trusted-client', 'owner@example.com', $this->now));
        self::assertTrue($this->limiter->isAllowed('another-client', 'owner@example.com', $this->now));
        self::assertTrue($this->limiter->isAllowed('trusted-client', 'other@example.com', $this->now));
    }

    public function testFailureWindowResetsAfterConfiguredDuration(): void
    {
        $this->limiter->recordFailure('trusted-client', 'owner@example.com', $this->now);
        $this->limiter->recordFailure('trusted-client', 'owner@example.com', $this->now);
        $this->limiter->recordFailure('trusted-client', 'owner@example.com', $this->now->modify('+60 seconds'));
        self::assertTrue($this->limiter->isAllowed('trusted-client', 'owner@example.com', $this->now->modify('+60 seconds')));
    }

    public function testRateLimitStorageDoesNotPersistRawClientOrEmail(): void
    {
        $this->limiter->recordFailure('private-client-key', 'private@example.com', $this->now);
        $row = $this->database->query('SELECT key_hash FROM login_rate_limits')->fetchColumn();
        self::assertIsString($row);
        self::assertSame(64, strlen($row));
        self::assertStringNotContainsString('private', $row);
    }

    public function testRequiresNonEmptyTrustedClientAndEmailKeys(): void
    {
        $this->expectException(DomainException::class);
        $this->limiter->recordFailure('', 'owner@example.com', $this->now);
    }
}
