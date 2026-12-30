<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Adapters\Sqlite;

use BridgeWork\FlowCore\Ports\FinancialHistoryRepository;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PDOException;

final readonly class SqliteFinancialHistoryRepository implements FinancialHistoryRepository
{
    public function __construct(private PDO $connection) {}

    public function findInvoice(string $tenantId, string $visitId): ?array
    {
        $query = $this->connection->prepare(
            'SELECT visit_id, amount_due_minor, currency, issued_at
             FROM visit_invoices WHERE tenant_id = :tenant_id AND visit_id = :visit_id'
        );
        $query->execute(['tenant_id' => $tenantId, 'visit_id' => $visitId]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if ($row === false) return null;
        return [
            'visit_id' => (string) $row['visit_id'],
            'amount_due_minor' => (int) $row['amount_due_minor'],
            'currency' => (string) $row['currency'],
            'issued_at' => self::fromMicroseconds((int) $row['issued_at']),
        ];
    }

    public function listPayments(string $tenantId, string $visitId, int $limit, int $offset): array
    {
        $count = $this->connection->prepare('SELECT COUNT(*) FROM captured_payments WHERE tenant_id = :tenant_id AND visit_id = :visit_id');
        $count->execute(['tenant_id' => $tenantId, 'visit_id' => $visitId]);
        $total = (int) $count->fetchColumn();
        $query = $this->connection->prepare(
            'SELECT id, visit_id, reference, amount_minor, currency, method, captured_at,
                    actor_id, tendered_minor, change_minor
             FROM captured_payments WHERE tenant_id = :tenant_id AND visit_id = :visit_id
             ORDER BY captured_at DESC, id DESC LIMIT :limit OFFSET :offset'
        );
        $query->bindValue(':tenant_id', $tenantId, PDO::PARAM_STR);
        $query->bindValue(':visit_id', $visitId, PDO::PARAM_STR);
        $query->bindValue(':limit', $limit, PDO::PARAM_INT);
        $query->bindValue(':offset', $offset, PDO::PARAM_INT);
        $query->execute();
        $items = [];
        while (($row = $query->fetch(PDO::FETCH_ASSOC)) !== false) {
            $items[] = [
                'id' => (string) $row['id'], 'visit_id' => (string) $row['visit_id'],
                'reference' => (string) $row['reference'], 'amount_minor' => (int) $row['amount_minor'],
                'currency' => (string) $row['currency'], 'method' => (string) $row['method'],
                'captured_at' => self::fromMicroseconds((int) $row['captured_at']),
                'actor_id' => (string) $row['actor_id'],
                'tendered_minor' => $row['tendered_minor'] === null ? null : (int) $row['tendered_minor'],
                'change_minor' => (int) $row['change_minor'],
            ];
        }
        return ['items' => $items, 'total' => $total];
    }

    public function listRefunds(string $tenantId, string $paymentId, int $limit, int $offset): array
    {
        $count = $this->connection->prepare(
            'SELECT COUNT(*) FROM refunds refund
             INNER JOIN captured_payments payment ON payment.tenant_id = refund.tenant_id AND payment.id = refund.payment_id
             WHERE refund.tenant_id = :tenant_id AND refund.payment_id = :payment_id'
        );
        $count->execute(['tenant_id' => $tenantId, 'payment_id' => $paymentId]);
        $total = (int) $count->fetchColumn();
        $query = $this->connection->prepare(
            'SELECT refund.id, payment.reference AS original_payment_reference,
                    refund.amount_minor, refund.currency, refund.refunded_at, refund.reason
             FROM refunds refund
             INNER JOIN captured_payments payment ON payment.tenant_id = refund.tenant_id AND payment.id = refund.payment_id
             WHERE refund.tenant_id = :tenant_id AND refund.payment_id = :payment_id
             ORDER BY refund.refunded_at DESC, refund.id DESC LIMIT :limit OFFSET :offset'
        );
        $query->bindValue(':tenant_id', $tenantId, PDO::PARAM_STR);
        $query->bindValue(':payment_id', $paymentId, PDO::PARAM_STR);
        $query->bindValue(':limit', $limit, PDO::PARAM_INT);
        $query->bindValue(':offset', $offset, PDO::PARAM_INT);
        $query->execute();
        $items = [];
        while (($row = $query->fetch(PDO::FETCH_ASSOC)) !== false) {
            $items[] = [
                'id' => (string) $row['id'],
                'original_payment_reference' => (string) $row['original_payment_reference'],
                'amount_minor' => (int) $row['amount_minor'],
                'currency' => (string) $row['currency'],
                'refunded_at' => self::fromMicroseconds((int) $row['refunded_at']),
                'reason' => (string) $row['reason'],
            ];
        }
        return ['items' => $items, 'total' => $total];
    }

    private static function fromMicroseconds(int $value): string
    {
        $seconds = intdiv($value, 1_000_000);
        $microseconds = $value % 1_000_000;
        if ($microseconds < 0) { --$seconds; $microseconds += 1_000_000; }
        $dateTime = DateTimeImmutable::createFromFormat('U.u', sprintf('%d.%06d', $seconds, $microseconds), new DateTimeZone('UTC'));
        if ($dateTime === false) throw new PDOException('Stored financial timestamp is invalid.');
        return $dateTime->format(DATE_ATOM);
    }
}
