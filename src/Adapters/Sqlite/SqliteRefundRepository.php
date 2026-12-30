<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Adapters\Sqlite;

use BridgeWork\FlowCore\Cashier\Refund;
use BridgeWork\FlowCore\Ports\RefundRepository;
use BridgeWork\FlowCore\Shared\Money;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use PDO;
use RuntimeException;

final class SqliteRefundRepository implements RefundRepository
{
    public function __construct(private readonly PDO $connection)
    {
    }

    public function findForPayment(string $tenantId, string $paymentId): array
    {
        $statement = $this->connection->prepare(
            'SELECT refund.id, payment.reference, refund.amount_minor, refund.currency,
                    refund.refunded_at, refund.reason
             FROM refunds refund
             INNER JOIN captured_payments payment
               ON payment.tenant_id = refund.tenant_id AND payment.id = refund.payment_id
             WHERE refund.tenant_id = :tenant_id AND refund.payment_id = :payment_id
             ORDER BY refund.refunded_at, refund.id'
        );
        $statement->execute(['tenant_id' => $tenantId, 'payment_id' => $paymentId]);

        $refunds = [];
        while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
            $refunds[] = new Refund(
                (string) $row['id'],
                (string) $row['reference'],
                new Money((int) $row['amount_minor'], (string) $row['currency']),
                self::fromMicroseconds((int) $row['refunded_at']),
                (string) $row['reason']
            );
        }

        return $refunds;
    }

    public function totalRefundedForPayment(string $tenantId, string $paymentId, string $currency): Money
    {
        $statement = $this->connection->prepare(
            'SELECT COALESCE(SUM(amount_minor), 0)
             FROM refunds
             WHERE tenant_id = :tenant_id AND payment_id = :payment_id AND currency = :currency'
        );
        $statement->execute([
            'tenant_id' => $tenantId,
            'payment_id' => $paymentId,
            'currency' => $currency,
        ]);

        return new Money((int) $statement->fetchColumn(), $currency);
    }

    public function saveForTenant(string $tenantId, string $paymentId, Refund $refund, string $actorId): Refund
    {
        if (trim($tenantId) === '' || trim($actorId) === '') {
            throw new RuntimeException('Tenant and actor IDs are required to persist a refund.');
        }

        $payment = $this->connection->prepare(
            'SELECT reference, currency FROM captured_payments
             WHERE tenant_id = :tenant_id AND id = :payment_id'
        );
        $payment->execute(['tenant_id' => $tenantId, 'payment_id' => $paymentId]);
        $row = $payment->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            throw new DomainException('Original payment was not found for this tenant.');
        }
        if ((string) $row['reference'] !== $refund->originalPaymentReference
            || (string) $row['currency'] !== $refund->amount->currency) {
            throw new DomainException('Refund must match the original payment reference and currency.');
        }

        $statement = $this->connection->prepare(
            'INSERT INTO refunds
             (tenant_id, id, payment_id, amount_minor, currency, refunded_at, actor_id, reason)
             VALUES (:tenant_id, :id, :payment_id, :amount_minor, :currency, :refunded_at, :actor_id, :reason)'
        );
        $statement->execute([
            'tenant_id' => $tenantId,
            'id' => $refund->id,
            'payment_id' => $paymentId,
            'amount_minor' => $refund->amount->minor,
            'currency' => $refund->amount->currency,
            'refunded_at' => self::toMicroseconds($refund->refundedAt),
            'actor_id' => $actorId,
            'reason' => $refund->reason,
        ]);

        return $refund;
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
            throw new RuntimeException('Stored refund timestamp is invalid.');
        }

        return $dateTime;
    }
}
