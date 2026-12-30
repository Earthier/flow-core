<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Adapters\Pdo;

use BridgeWork\FlowCore\Ports\TransactionManager;
use PDO;
use LogicException;
use Throwable;

/**
 * PDO transaction manager with savepoint-backed nested operations.
 *
 * The caller owns the PDO connection and its configuration. This adapter does
 * not change isolation levels or enable driver-specific pragmas.
 */
final class PdoTransactionManager implements TransactionManager
{
    private int $depth = 0;

    public function __construct(private readonly PDO $connection)
    {
    }

    public function connection(): PDO
    {
        return $this->connection;
    }

    public function run(callable $operation): mixed
    {
        $level = $this->depth;
        $savepoint = 'flow_core_' . $level;

        if ($level === 0) {
            if ($this->connection->inTransaction()) {
                throw new LogicException('PDO connection already has an unmanaged transaction.');
            }
            $this->connection->beginTransaction();
        } else {
            $this->connection->exec('SAVEPOINT ' . $savepoint);
        }

        ++$this->depth;

        try {
            $result = $operation();
        } catch (Throwable $exception) {
            $this->depth = $level;
            $this->rollback($level, $savepoint);
            throw $exception;
        }

        $this->depth = $level;
        try {
            if ($level === 0) {
                $this->connection->commit();
            } else {
                $this->connection->exec('RELEASE SAVEPOINT ' . $savepoint);
            }
        } catch (Throwable $exception) {
            $this->rollback($level, $savepoint);
            throw $exception;
        }

        return $result;
    }

    private function rollback(int $level, string $savepoint): void
    {
        if ($level === 0) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            return;
        }

        $this->connection->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
        $this->connection->exec('RELEASE SAVEPOINT ' . $savepoint);
    }
}
