<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Adapters\Sqlite;

use BridgeWork\FlowCore\Cashier\CapturedPayment;
use BridgeWork\FlowCore\Cashier\PaymentMethod;
use BridgeWork\FlowCore\Ports\PaymentRepository;
use BridgeWork\FlowCore\Shared\Money;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RuntimeException;

final class SqlitePaymentRepository implements PaymentRepository
{
    public function __construct(private readonly PDO $connection)
    {
    }

    public function findForTenant(string $tenantId, string $paymentId): ?CapturedPayment
    {
        $statement = $this->connection->prepare(
            'SELECT * FROM captured_payments WHERE tenant_id = :tenant_id AND id = :payment_id'
        );
        $statement->execute(['tenant_id' => $tenantId, 'payment_id' => $paymentId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->hydrate($row);
    }

    public function findByReference(string $tenantId, string $reference): ?CapturedPayment
    {
        $statement = $this->connection->prepare(
            'SELECT * FROM captured_payments WHERE tenant_id = :tenant_id AND reference = :reference'
        );
        $statement->execute(['tenant_id' => $tenantId, 'reference' => $reference]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->hydrate($row);
    }

    public function findForVisit(string $tenantId, string $visitId): array
    {
        $statement = $this->connection->prepare(
            'SELECT * FROM captured_payments WHERE tenant_id = :tenant_id AND visit_id = :visit_id ORDER BY captured_at, id'
        );
        $statement->execute(['tenant_id' => $tenantId, 'visit_id' => $visitId]);

        $payments = [];
        while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
            $payments[] = $this->hydrate($row);
        }

        return $payments;
    }

    public function totalCapturedForVisit(string $tenantId, string $visitId, string $currency): Money
    {
        $statement = $this->connection->prepare(
            'SELECT COALESCE(SUM(amount_minor), 0)
             FROM captured_payments
             WHERE tenant_id = :tenant_id AND visit_id = :visit_id AND currency = :currency'
        );
        $statement->execute([
            'tenant_id' => $tenantId,
            'visit_id' => $visitId,
            'currency' => $currency,
        ]);

        return new Money((int) $statement->fetchColumn(), $currency);
    }

    public function saveForTenant(string $tenantId, CapturedPayment $payment): CapturedPayment
    {
        if (trim($tenantId) === '') {
            throw new RuntimeException('A tenant ID is required to persist a payment.');
        }

        $statement = $this->connection->prepare(
            'INSERT INTO captured_payments
             (tenant_id, id, visit_id, reference, amount_minor, currency, method,
              captured_at, actor_id, tendered_minor, change_minor)
             VALUES
             (:tenant_id, :id, :visit_id, :reference, :amount_minor, :currency, :method,
              :captured_at, :actor_id, :tendered_minor, :change_minor)'
        );
        $statement->execute([
            'tenant_id' => $tenantId,
            'id' => $payment->id,
            'visit_id' => $payment->visitId,
            'reference' => $payment->reference,
            'amount_minor' => $payment->amount->minor,
            'currency' => $payment->amount->currency,
            'method' => $payment->method->value,
            'captured_at' => self::toMicroseconds($payment->capturedAt),
            'actor_id' => $payment->actorId,
            'tendered_minor' => $payment->tenderedMinor,
            'change_minor' => $payment->changeMinor,
        ]);

        return $payment;
    }

    /** @param array<string, mixed> $row */
    private function hydrate(array $row): CapturedPayment
    {
        return new CapturedPayment(
            (string) $row['id'],
            (string) $row['visit_id'],
            (string) $row['reference'],
            new Money((int) $row['amount_minor'], (string) $row['currency']),
            PaymentMethod::from((string) $row['method']),
            self::fromMicroseconds((int) $row['captured_at']),
            (string) $row['actor_id'],
            $row['tendered_minor'] === null ? null : (int) $row['tendered_minor'],
            (int) $row['change_minor']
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
            throw new RuntimeException('Stored payment timestamp is invalid.');
        }

        return $dateTime;
    }
}
