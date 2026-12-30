<?php

declare(strict_types=1);

namespace BridgeWork\\FlowCore\\Tests\\Adapters\\Pdo;

use BridgeWork\\FlowCore\\Adapters\\Pdo\\PdoTransactionManager;
use PHPUnit\\Framework\\TestCase;
use RuntimeException;

final class PdoTransactionManagerTest extends TestCase
{
    public function testCommitsSuccessfulOperation(): void
    {
        if (!in_array('sqlite', \\PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('PDO SQLite driver is not installed.');
        }

        $pdo = new \\PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE checks (value TEXT NOT NULL)');
        $transactions = new PdoTransactionManager($pdo);

        $result = $transactions->run(function () use ($pdo): string {
            $pdo->exec("INSERT INTO checks (value) VALUES ('committed')");
            return 'ok';
        });

        self::assertSame('ok', $result);
        self::assertSame('committed', $pdo->query('SELECT value FROM checks')->fetchColumn());
        self::assertFalse($pdo->inTransaction());
    }

    public function testRollsBackFailedOperation(): void
    {
        if (!in_array('sqlite', \\PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('PDO SQLite driver is not installed.');
        }

        $pdo = new \\PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE checks (value TEXT NOT NULL)');
        $transactions = new PdoTransactionManager($pdo);

        try {
            $transactions->run(function () use ($pdo): void {
                $pdo->exec("INSERT INTO checks (value) VALUES ('rolled-back')");
                throw new RuntimeException('expected failure');
            });
            self::fail('Expected operation exception was not thrown.');
        } catch (RuntimeException $exception) {
            self::assertSame('expected failure', $exception->getMessage());
        }

        self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM checks')->fetchColumn());
        self::assertFalse($pdo->inTransaction());
    }

    public function testNestedFailureCanBeCaughtWithoutRollingBackOuterWork(): void
    {
        if (!in_array('sqlite', \\PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('PDO SQLite driver is not installed.');
        }

        $pdo = new \\PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE checks (value TEXT NOT NULL)');
        $transactions = new PdoTransactionManager($pdo);

        $transactions->run(function () use ($pdo, $transactions): void {
            $pdo->exec("INSERT INTO checks (value) VALUES ('outer')");
            try {
                $transactions->run(function () use ($pdo): void {
                    $pdo->exec("INSERT INTO checks (value) VALUES ('inner')");
                    throw new RuntimeException('inner failure');
                });
            } catch (RuntimeException) {
                // The outer transaction deliberately continues.
            }
            $pdo->exec("INSERT INTO checks (value) VALUES ('outer-after')");
        });

        $values = $pdo->query('SELECT value FROM checks ORDER BY rowid')->fetchAll(\\PDO::FETCH_COLUMN);
        self::assertSame(['outer', 'outer-after'], $values);
    }
}
