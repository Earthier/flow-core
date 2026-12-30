<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Adapters\Sqlite;

use BridgeWork\FlowCore\Ports\ConcurrencyException;
use BridgeWork\FlowCore\Ports\VisitRepository;
use BridgeWork\FlowCore\Shared\Money;
use BridgeWork\FlowCore\Visit\Visit;
use BridgeWork\FlowCore\Visit\VisitStatus;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RuntimeException;

final class SqliteVisitRepository implements VisitRepository
{
    public function __construct(private readonly PDO $connection)
    {
    }

    public function findForTenant(string $tenantId, string $visitId): ?Visit
    {
        $statement = $this->connection->prepare(
            'SELECT * FROM visits WHERE tenant_id = :tenant_id AND id = :visit_id'
        );
        $statement->execute(['tenant_id' => $tenantId, 'visit_id' => $visitId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->hydrate($row);
    }

    public function findForAppointment(string $tenantId, string $appointmentId): ?Visit
    {
        $statement = $this->connection->prepare(
            'SELECT * FROM visits WHERE tenant_id = :tenant_id AND appointment_id = :appointment_id'
        );
        $statement->execute(['tenant_id' => $tenantId, 'appointment_id' => $appointmentId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->hydrate($row);
    }

    public function saveForTenant(string $tenantId, Visit $visit): Visit
    {
        if (trim($tenantId) === '') {
            throw new RuntimeException('A tenant ID is required to persist a visit.');
        }

        $find = $this->connection->prepare(
            'SELECT version FROM visits WHERE tenant_id = :tenant_id AND id = :visit_id'
        );
        $find->execute(['tenant_id' => $tenantId, 'visit_id' => $visit->id]);
        $storedVersion = $find->fetchColumn();
        $now = self::toMicroseconds(new DateTimeImmutable('now', new DateTimeZone('UTC')));
        $parameters = [
            'tenant_id' => $tenantId,
            'id' => $visit->id,
            'appointment_id' => $visit->appointmentId,
            'customer_id' => $visit->customerId,
            'status' => $visit->status->value,
            'checked_in_at' => self::toMicroseconds($visit->checkedInAt),
            'service_started_at' => self::nullableMicroseconds($visit->serviceStartedAt),
            'service_completed_at' => self::nullableMicroseconds($visit->serviceCompletedAt),
            'awaiting_payment_at' => self::nullableMicroseconds($visit->awaitingPaymentAt),
            'completed_at' => self::nullableMicroseconds($visit->completedAt),
            'voided_at' => self::nullableMicroseconds($visit->voidedAt),
            'updated_at' => $now,
        ];

        if ($storedVersion === false) {
            if ($visit->version !== 1) {
                throw new ConcurrencyException('A new visit must start at version 1.');
            }
            $insert = $this->connection->prepare(
                'INSERT INTO visits
                 (tenant_id, id, appointment_id, customer_id, status, checked_in_at,
                  service_started_at, service_completed_at, awaiting_payment_at,
                  completed_at, voided_at, version, created_at, updated_at)
                 VALUES
                 (:tenant_id, :id, :appointment_id, :customer_id, :status, :checked_in_at,
                  :service_started_at, :service_completed_at, :awaiting_payment_at,
                  :completed_at, :voided_at, 1, :updated_at, :updated_at)'
            );
            $insert->execute($parameters);

            return $visit->withVersion(1);
        }

        if ((int) $storedVersion !== $visit->version) {
            throw new ConcurrencyException('Visit was changed by another operation; reload before saving.');
        }

        $update = $this->connection->prepare(
            'UPDATE visits
             SET status = :status,
                 checked_in_at = :checked_in_at,
                 service_started_at = :service_started_at,
                 service_completed_at = :service_completed_at,
                 awaiting_payment_at = :awaiting_payment_at,
                 completed_at = :completed_at,
                 voided_at = :voided_at,
                 version = version + 1,
                 updated_at = :updated_at
             WHERE tenant_id = :tenant_id AND id = :id AND version = :version'
        );
        $update->execute([
            'status' => $visit->status->value,
            'checked_in_at' => self::toMicroseconds($visit->checkedInAt),
            'service_started_at' => self::nullableMicroseconds($visit->serviceStartedAt),
            'service_completed_at' => self::nullableMicroseconds($visit->serviceCompletedAt),
            'awaiting_payment_at' => self::nullableMicroseconds($visit->awaitingPaymentAt),
            'completed_at' => self::nullableMicroseconds($visit->completedAt),
            'voided_at' => self::nullableMicroseconds($visit->voidedAt),
            'updated_at' => $now,
            'tenant_id' => $tenantId,
            'id' => $visit->id,
            'version' => $visit->version,
        ]);

        if ($update->rowCount() !== 1) {
            throw new ConcurrencyException('Visit changed during save; reload before retrying.');
        }

        return $visit->withVersion($visit->version + 1);
    }

    /** @param array<string, mixed> $row */
    private function hydrate(array $row): Visit
    {
        return Visit::reconstitute(
            (string) $row['id'],
            (string) $row['appointment_id'],
            (string) $row['customer_id'],
            VisitStatus::from((string) $row['status']),
            self::fromMicroseconds((int) $row['checked_in_at']),
            self::nullableFromMicroseconds($row['service_started_at']),
            self::nullableFromMicroseconds($row['service_completed_at']),
            self::nullableFromMicroseconds($row['awaiting_payment_at']),
            self::nullableFromMicroseconds($row['completed_at']),
            self::nullableFromMicroseconds($row['voided_at']),
            (int) $row['version']
        );
    }

    private static function toMicroseconds(DateTimeImmutable $dateTime): int
    {
        return ($dateTime->getTimestamp() * 1_000_000) + (int) $dateTime->format('u');
    }

    private static function nullableMicroseconds(?DateTimeImmutable $dateTime): ?int
    {
        return $dateTime === null ? null : self::toMicroseconds($dateTime);
    }

    private static function nullableFromMicroseconds(mixed $value): ?DateTimeImmutable
    {
        return $value === null ? null : self::fromMicroseconds((int) $value);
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
            throw new RuntimeException('Stored visit timestamp is invalid.');
        }

        return $dateTime;
    }
}
