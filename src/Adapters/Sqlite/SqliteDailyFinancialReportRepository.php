<?php

declare(strict_types=1);

namespace BridgeWork\\FlowCore\\Adapters\\Sqlite;

use BridgeWork\\FlowCore\\Ports\\DailyFinancialReportRepository;
use PDO;

final readonly class SqliteDailyFinancialReportRepository implements DailyFinancialReportRepository
{
    public function __construct(private PDO $connection) {}

    public function summarize(string $tenantId, int $startAt, int $endAt): array
    {
        $paymentsQuery = $this->connection->prepare(
            'SELECT currency, method, SUM(amount_minor) AS total_minor, COUNT(*) AS record_count
               FROM captured_payments
              WHERE tenant_id = :tenant_id AND captured_at >= :start_at AND captured_at < :end_at
              GROUP BY currency, method
              ORDER BY currency ASC, method ASC'
        );
        $paymentsQuery->execute(['tenant_id' => $tenantId, 'start_at' => $startAt, 'end_at' => $endAt]);
        $payments = [];
        while (($row = $paymentsQuery->fetch(PDO::FETCH_ASSOC)) !== false) {
            $payments[] = [
                'currency' => (string) $row['currency'],
                'method' => (string) $row['method'],
                'total_minor' => (int) $row['total_minor'],
                'count' => (int) $row['record_count'],
            ];
        }

        $refundsQuery = $this->connection->prepare(
            'SELECT currency, SUM(amount_minor) AS total_minor, COUNT(*) AS record_count
               FROM refunds
              WHERE tenant_id = :tenant_id AND refunded_at >= :start_at AND refunded_at < :end_at
              GROUP BY currency
              ORDER BY currency ASC'
        );
        $refundsQuery->execute(['tenant_id' => $tenantId, 'start_at' => $startAt, 'end_at' => $endAt]);
        $refunds = [];
        while (($row = $refundsQuery->fetch(PDO::FETCH_ASSOC)) !== false) {
            $refunds[] = [
                'currency' => (string) $row['currency'],
                'total_minor' => (int) $row['total_minor'],
                'count' => (int) $row['record_count'],
            ];
        }

        return ['payments' => $payments, 'refunds' => $refunds];
    }
}
