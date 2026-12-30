<?php

declare(strict_types=1);

namespace BridgeWork\\FlowCore\\Adapters\\Sqlite;

use BridgeWork\\FlowCore\\Ports\\IdempotencyStore;
use BridgeWork\\FlowCore\\Adapters\\Pdo\\PdoTransactionManager;
use BridgeWork\\FlowCore\\Shared\\IdempotencyKey;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use JsonException;
use PDO;
use RuntimeException;

final class SqliteIdempotencyStore implements IdempotencyStore
{
    public function __construct(
        private readonly PDO $connection,
        private readonly PdoTransactionManager $transactions,
    ) {
        if ($transactions->connection() !== $connection) {
            throw new RuntimeException('Idempotency storage and transaction manager must share the same PDO connection.');
        }
    }

    public function execute(
        string $tenantId,
        IdempotencyKey $key,
        string $requestHash,
        callable $operation,
    ): mixed {
        if (trim($tenantId) === '' || trim($requestHash) === '') {
            throw new DomainException('Tenant ID and request hash are required for idempotency.');
        }

        return $this->transactions->run(function () use ($tenantId, $key, $requestHash, $operation): mixed {
            $nowDate = new DateTimeImmutable('now', new DateTimeZone('UTC'));
            $now = ($nowDate->getTimestamp() * 1_000_000) + (int) $nowDate->format('u');

            $claim = $this->connection->prepare(
                "INSERT OR IGNORE INTO idempotency_records
                 (tenant_id, key, request_hash, state, response_json, created_at, expires_at)
                 VALUES (:tenant_id, :key, :request_hash, 'in_progress', NULL, :created_at, NULL)"
            );
            $claim->execute([
                'tenant_id' => $tenantId,
                'key' => $key->value,
                'request_hash' => $requestHash,
                'created_at' => $now,
            ]);
            $claimed = $claim->rowCount() === 1;

            $lookup = $this->connection->prepare(
                'SELECT request_hash, state, response_json
                 FROM idempotency_records
                 WHERE tenant_id = :tenant_id AND key = :key'
            );
            $lookup->execute(['tenant_id' => $tenantId, 'key' => $key->value]);
            $record = $lookup->fetch(PDO::FETCH_ASSOC);

            if ($record === false) {
                throw new RuntimeException('Idempotency claim could not be read after insertion.');
            }
            if (!hash_equals((string) $record['request_hash'], $requestHash)) {
                throw new DomainException('Idempotency key was already used with a different request.');
            }

            if (!$claimed) {
                if ($record['state'] !== 'completed' || !is_string($record['response_json'])) {
                    throw new RuntimeException('An earlier operation with this idempotency key is still in progress.');
                }

                try {
                    return json_decode($record['response_json'], true, 512, JSON_THROW_ON_ERROR);
                } catch (JsonException $exception) {
                    throw new RuntimeException('Stored idempotency response is invalid JSON.', 0, $exception);
                }
            }

            $result = $operation();
            try {
                $encoded = json_encode($result, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
                $normalized = json_decode($encoded, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                throw new RuntimeException('Idempotent operation results must be JSON-serializable.', 0, $exception);
            }

            $complete = $this->connection->prepare(
                "UPDATE idempotency_records
                 SET state = 'completed', response_json = :response_json
                 WHERE tenant_id = :tenant_id AND key = :key
                   AND request_hash = :request_hash AND state = 'in_progress'"
            );
            $complete->execute([
                'response_json' => $encoded,
                'tenant_id' => $tenantId,
                'key' => $key->value,
                'request_hash' => $requestHash,
            ]);

            if ($complete->rowCount() !== 1) {
                throw new RuntimeException('Idempotency result could not be committed.');
            }

            return $normalized;
        });
    }
}
