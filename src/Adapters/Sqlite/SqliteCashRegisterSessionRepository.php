<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Adapters\Sqlite;

use BridgeWork\FlowCore\Adapters\Pdo\ConcurrencyException;
use BridgeWork\FlowCore\Adapters\Pdo\PdoTransactionManager;
use BridgeWork\FlowCore\Cashier\CashMovementType;
use BridgeWork\FlowCore\Cashier\CashRegisterCloseout;
use BridgeWork\FlowCore\Cashier\CashRegisterMovement;
use BridgeWork\FlowCore\Cashier\CashRegisterSession;
use BridgeWork\FlowCore\Ports\CashRegisterSessionRepository;
use BridgeWork\FlowCore\Shared\Money;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RuntimeException;

final class SqliteCashRegisterSessionRepository implements CashRegisterSessionRepository
{
    public function __construct(
        private readonly PDO $connection,
        private readonly PdoTransactionManager $transactions,
    ) {
        if ($transactions->connection() !== $connection) {
            throw new RuntimeException('Register repository and transaction manager must share the same PDO connection.');
        }
    }

    public function findForTenant(string $tenantId, string $sessionId): ?CashRegisterSession
    {
        $statement = $this->connection->prepare(
            'SELECT * FROM register_sessions WHERE tenant_id = :tenant_id AND id = :session_id'
        );
        $statement->execute(['tenant_id' => $tenantId, 'session_id' => $sessionId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->hydrate($row);
    }

    public function findOpenForRegister(string $tenantId, string $registerId): ?CashRegisterSession
    {
        $statement = $this->connection->prepare(
            'SELECT * FROM register_sessions
             WHERE tenant_id = :tenant_id AND register_id = :register_id AND closed_at IS NULL'
        );
        $statement->execute(['tenant_id' => $tenantId, 'register_id' => $registerId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->hydrate($row);
    }

    public function saveForTenant(string $tenantId, CashRegisterSession $session): CashRegisterSession
    {
        if (trim($tenantId) === '') {
            throw new RuntimeException('A tenant ID is required to persist a register session.');
        }

        return $this->transactions->run(function () use ($tenantId, $session): CashRegisterSession {
            $find = $this->connection->prepare(
                'SELECT version FROM register_sessions WHERE tenant_id = :tenant_id AND id = :session_id'
            );
            $find->execute(['tenant_id' => $tenantId, 'session_id' => $session->id]);
            $storedVersion = $find->fetchColumn();

            if ($storedVersion === false) {
                if ($session->version !== 1) {
                    throw new ConcurrencyException('A new register session must start at version 1.');
                }
                $insert = $this->connection->prepare(
                    'INSERT INTO register_sessions
                     (tenant_id, id, register_id, opened_by, opened_at, opening_float_minor, currency,
                      closed_at, closed_by, counted_balance_minor, version)
                     VALUES
                     (:tenant_id, :id, :register_id, :opened_by, :opened_at, :opening_float_minor, :currency,
                      :closed_at, :closed_by, :counted_balance_minor, 1)'
                );
                $insert->execute($this->sessionParameters($tenantId, $session));
                $savedVersion = 1;
            } else {
                if ((int) $storedVersion !== $session->version) {
                    throw new ConcurrencyException('Register session was changed by another operation; reload before saving.');
                }

                $update = $this->connection->prepare(
                    'UPDATE register_sessions
                     SET closed_at = :closed_at,
                         closed_by = :closed_by,
                         counted_balance_minor = :counted_balance_minor,
                         version = version + 1
                     WHERE tenant_id = :tenant_id AND id = :id AND version = :version'
                );
                $parameters = [
                    'closed_at' => $session->closeout === null ? null : self::toMicroseconds($session->closeout->closedAt),
                    'closed_by' => $session->closeout?->closedBy,
                    'counted_balance_minor' => $session->closeout?->countedBalance->minor,
                    'tenant_id' => $tenantId,
                    'id' => $session->id,
                    'version' => $session->version,
                ];
                $update->execute($parameters);

                if ($update->rowCount() !== 1) {
                    throw new ConcurrencyException('Register session changed during save; reload before retrying.');
                }
                $savedVersion = $session->version + 1;
            }

            $this->appendMovements($tenantId, $session);

            return $session->withVersion($savedVersion);
        });
    }

    /** @return array<string, int|string|null> */
    private function sessionParameters(string $tenantId, CashRegisterSession $session): array
    {
        return [
            'tenant_id' => $tenantId,
            'id' => $session->id,
            'register_id' => $session->registerId,
            'opened_by' => $session->openedBy,
            'opened_at' => self::toMicroseconds($session->openedAt),
            'opening_float_minor' => $session->openingFloat->minor,
            'currency' => $session->openingFloat->currency,
            'closed_at' => $session->closeout === null ? null : self::toMicroseconds($session->closeout->closedAt),
            'closed_by' => $session->closeout?->closedBy,
            'counted_balance_minor' => $session->closeout?->countedBalance->minor,
        ];
    }

    private function appendMovements(string $tenantId, CashRegisterSession $session): void
    {
        $existingQuery = $this->connection->prepare(
            'SELECT reference, movement_type, amount_minor, currency, occurred_at, actor_id
             FROM register_movements WHERE tenant_id = :tenant_id AND session_id = :session_id'
        );
        $existingQuery->execute(['tenant_id' => $tenantId, 'session_id' => $session->id]);
        $existing = [];
        foreach ($existingQuery->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $existing[(string) $row['reference']] = $row;
        }

        $insert = $this->connection->prepare(
            'INSERT INTO register_movements
             (tenant_id, id, session_id, reference, movement_type, amount_minor, currency, occurred_at, actor_id)
             VALUES (:tenant_id, :id, :session_id, :reference, :movement_type, :amount_minor, :currency, :occurred_at, :actor_id)'
        );

        $seenReferences = [];
        foreach ($session->movements as $movement) {
            $seenReferences[$movement->reference] = true;
            if ($movement->occurredAt === null || $movement->actorId === null) {
                throw new RuntimeException('Persisted register movements require an actor ID and occurrence timestamp.');
            }
            $occurredAt = self::toMicroseconds($movement->occurredAt);
            $row = $existing[$movement->reference] ?? null;
            if ($row !== null) {
                if ((string) $row['movement_type'] !== $movement->type->value
                    || (int) $row['amount_minor'] !== $movement->amount->minor
                    || (string) $row['currency'] !== $movement->amount->currency
                    || (int) $row['occurred_at'] !== $occurredAt
                    || (string) $row['actor_id'] !== $movement->actorId) {
                    throw new ConcurrencyException('An existing register movement cannot be changed.');
                }
                continue;
            }

            $insert->execute([
                'tenant_id' => $tenantId,
                'id' => hash('sha256', $session->id . ':' . $movement->reference),
                'session_id' => $session->id,
                'reference' => $movement->reference,
                'movement_type' => $movement->type->value,
                'amount_minor' => $movement->amount->minor,
                'currency' => $movement->amount->currency,
                'occurred_at' => $occurredAt,
                'actor_id' => $movement->actorId,
            ]);
        }

        foreach (array_keys($existing) as $reference) {
            if (!isset($seenReferences[$reference])) {
                throw new ConcurrencyException('Persisted register movements cannot be removed from a session.');
            }
        }
    }

    /** @param array<string, mixed> $row */
    private function hydrate(array $row): CashRegisterSession
    {
        $movementQuery = $this->connection->prepare(
            'SELECT movement_type, amount_minor, currency, reference, occurred_at, actor_id
             FROM register_movements WHERE tenant_id = :tenant_id AND session_id = :session_id
             ORDER BY occurred_at, id'
        );
        $movementQuery->execute(['tenant_id' => $row['tenant_id'], 'session_id' => $row['id']]);
        $movements = [];
        while (($movement = $movementQuery->fetch(PDO::FETCH_ASSOC)) !== false) {
            $type = CashMovementType::from((string) $movement['movement_type']);
            $money = new Money((int) $movement['amount_minor'], (string) $movement['currency']);
            $movements[] = new CashRegisterMovement(
                $type,
                $money,
                (string) $movement['reference'],
                self::fromMicroseconds((int) $movement['occurred_at']),
                (string) $movement['actor_id']
            );
        }

        $closeout = null;
        if ($row['closed_at'] !== null) {
            $expected = (new Money((int) $row['opening_float_minor'], (string) $row['currency']));
            foreach ($movements as $movement) {
                $expected = $expected->add($movement->effect());
            }
            $closeout = new CashRegisterCloseout(
                $expected,
                new Money((int) $row['counted_balance_minor'], (string) $row['currency']),
                self::fromMicroseconds((int) $row['closed_at']),
                (string) $row['closed_by']
            );
        }

        return CashRegisterSession::reconstitute(
            (string) $row['id'],
            (string) $row['register_id'],
            (string) $row['opened_by'],
            self::fromMicroseconds((int) $row['opened_at']),
            new Money((int) $row['opening_float_minor'], (string) $row['currency']),
            $movements,
            $closeout,
            (int) $row['version']
        );
    }

    private static function toMicroseconds(DateTimeImmutable $dateTime): int
    {
        return ($dateTime->getTimestamp() * 1_000_000) + (int) $dateTime->format('u');
    }

    private static function fromMicroseconds(int $value): DateTimeImmutable
    {
        $seconds = intdiv($value, 1_000_000);
        $microseconds = $value % 1_000_000;
        if ($microseconds < 0) {
            --$seconds;
            $microseconds += 1_000_000;
        }
        $dateTime = DateTimeImmutable::createFromFormat(
            'U.u',
            sprintf('%d.%06d', $seconds, $microseconds),
            new DateTimeZone('UTC')
        );
        if ($dateTime === false) {
            throw new RuntimeException('Stored register timestamp is invalid.');
        }

        return $dateTime;
    }
}
