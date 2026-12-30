<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Adapters\Sqlite;

use BridgeWork\FlowCore\Booking\Appointment;
use BridgeWork\FlowCore\Booking\BookingStatus;
use BridgeWork\FlowCore\Booking\TimeRange;
use BridgeWork\FlowCore\Ports\BookingRepository;
use BridgeWork\FlowCore\Shared\Money;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RuntimeException;

final class SqliteBookingRepository implements BookingRepository
{
    public function __construct(private readonly PDO $connection)
    {
    }

    public function findForTenant(string $tenantId, string $appointmentId): ?Appointment
    {
        $statement = $this->connection->prepare(
            'SELECT id, customer_id, service_id, staff_id, starts_at, ends_at, price_minor, currency, status
             FROM appointments
             WHERE tenant_id = :tenant_id AND id = :appointment_id'
        );
        $statement->execute([
            'tenant_id' => $tenantId,
            'appointment_id' => $appointmentId,
        ]);

        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->hydrate($row);
    }

    public function findConflictsForStaff(
        string $tenantId,
        string $staffId,
        TimeRange $requestedTime,
        ?string $excludeAppointmentId = null,
    ): array {
        $sql = "SELECT id, customer_id, service_id, staff_id, starts_at, ends_at, price_minor, currency, status
                FROM appointments
                WHERE tenant_id = :tenant_id
                  AND staff_id = :staff_id
                  AND status NOT IN ('cancelled', 'no_show')
                  AND starts_at < :requested_end
                  AND ends_at > :requested_start";

        $parameters = [
            'tenant_id' => $tenantId,
            'staff_id' => $staffId,
            'requested_start' => self::toMicroseconds($requestedTime->start),
            'requested_end' => self::toMicroseconds($requestedTime->end),
        ];

        if ($excludeAppointmentId !== null) {
            $sql .= ' AND id <> :exclude_id';
            $parameters['exclude_id'] = $excludeAppointmentId;
        }

        $sql .= ' ORDER BY starts_at, id';
        $statement = $this->connection->prepare($sql);
        $statement->execute($parameters);

        $appointments = [];
        while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
            $appointments[] = $this->hydrate($row);
        }

        return $appointments;
    }

    public function saveForTenant(string $tenantId, Appointment $appointment): void
    {
        if (trim($tenantId) === '') {
            throw new RuntimeException('A tenant ID is required to persist an appointment.');
        }

        $statement = $this->connection->prepare(
            'INSERT INTO appointments
             (tenant_id, id, customer_id, service_id, staff_id, starts_at, ends_at,
              price_minor, currency, status, created_at, updated_at)
             VALUES
             (:tenant_id, :id, :customer_id, :service_id, :staff_id, :starts_at, :ends_at,
              :price_minor, :currency, :status, :created_at, :updated_at)
             ON CONFLICT (tenant_id, id) DO UPDATE SET
                customer_id = excluded.customer_id,
                service_id = excluded.service_id,
                staff_id = excluded.staff_id,
                starts_at = excluded.starts_at,
                ends_at = excluded.ends_at,
                price_minor = excluded.price_minor,
                currency = excluded.currency,
                status = excluded.status,
                version = appointments.version + 1,
                updated_at = excluded.updated_at'
        );

        $now = self::toMicroseconds(new DateTimeImmutable('now', new DateTimeZone('UTC')));
        $statement->execute([
            'tenant_id' => $tenantId,
            'id' => $appointment->id,
            'customer_id' => $appointment->customerId,
            'service_id' => $appointment->serviceId,
            'staff_id' => $appointment->staffId,
            'starts_at' => self::toMicroseconds($appointment->scheduledTime->start),
            'ends_at' => self::toMicroseconds($appointment->scheduledTime->end),
            'price_minor' => $appointment->quotedPrice->minor,
            'currency' => $appointment->quotedPrice->currency,
            'status' => $appointment->status->value,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /** @param array<string, mixed> $row */
    private function hydrate(array $row): Appointment
    {
        return new Appointment(
            id: (string) $row['id'],
            customerId: (string) $row['customer_id'],
            serviceId: (string) $row['service_id'],
            staffId: $row['staff_id'] === null ? null : (string) $row['staff_id'],
            scheduledTime: new TimeRange(
                self::fromMicroseconds((int) $row['starts_at']),
                self::fromMicroseconds((int) $row['ends_at']),
            ),
            quotedPrice: new Money((int) $row['price_minor'], (string) $row['currency']),
            status: BookingStatus::from((string) $row['status']),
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
            throw new RuntimeException('Stored appointment timestamp is invalid.');
        }

        return $dateTime;
    }
}
