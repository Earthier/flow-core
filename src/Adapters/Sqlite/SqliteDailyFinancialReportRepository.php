<?php

declare(strict_types=1);

namespace BridgeWork\\FlowCore\\Adapters\\Sqlite;

use BridgeWork\\FlowCore\\Ports\\DailyFinancialReportRepository;
use PDO;

final readonly class SqliteDailyFinancialReportRepository implements DailyFinancialReportRepository
{
    public function __construct(private PDO $connection) {}

    public function dailySummary(string $tenantId, int $fromMicros, int $toMicros): array
    {
        $payments = $this->connection->prepare(
            "SELECT strftime('%Y-%m-%d', captured_at / 1000000, 'unixepoch') AS report_date,
                    currency, method, SUM(amount_minor) AS amount_minor, COUNT(*) AS item_count
             FROM captured_payments
             WHERE tenant_id = :tenant_id AND captured_at >= :from_at AND captured_at < :to_at
             GROUP BY report_date, currency, method
             ORDER BY report_date ASC, currency ASC, method ASC"
        );
        $payments->execute(['tenant_id' => $tenantId, 'from_at' => $fromMicros, 'to_at' => $toMicros]);

        $days = [];
        while (($row = $payments->fetch(PDO::FETCH_ASSOC)) !== false) {
            $date = (string) $row['report_date'];
            $currency = (string) $row['currency'];
            $key = $date . '|' . $currency;
            $days[$key] ??= [
                'date' => $date, 'currency' => $currency, 'captured_minor' => 0,
                'refunded_minor' => 0, 'payment_count' => 0, 'refund_count' => 0,
                'payment_methods' => [],
            ];
            $method = (string) $row['method'];
            $amount = (int) $row['amount_minor'];
            $days[$key]['captured_minor'] += $amount;
            $days[$key]['payment_count'] += (int) $row['item_count'];
            $days[$key]['payment_methods'][$method] = $amount;
        }

        $refunds = $this->connection->prepare(
            "SELECT strftime('%Y-%m-%d', refunded_at / 1000000, 'unixepoch') AS report_date,
                    currency, SUM(amount_minor) AS amount_minor, COUNT(*) AS item_count
             FROM refunds
             WHERE tenant_id = :tenant_id AND refunded_at >= :from_at AND refunded_at < :to_at
             GROUP BY report_date, currency
             ORDER BY report_date ASC, currency ASC"
        );
        $refunds->execute(['tenant_id' => $tenantId, 'from_at' => $fromMicros, 'to_at' => $toMicros]);
        while (($row = $refunds->fetch(PDO::FETCH_ASSOC)) !== false) {
            $date = (string) $row['report_date'];
            $currency = (string) $row['currency'];
            $key = $date . '|' . $currency;
            $days[$key] ??= [
                'date' => $date, 'currency' => $currency, 'captured_minor' => 0,
                'refunded_minor' => 0, 'payment_count' => 0, 'refund_count' => 0,
                'payment_methods' => [],
            ];
            $days[$key]['refunded_minor'] = (int) $row['amount_minor'];
            $days[$key]['refund_count'] = (int) $row['item_count'];
        }

        $items = array_values($days);
        foreach ($items as &$item) {
            $item['net_collected_minor'] = $item['captured_minor'] - $item['refunded_minor'];
            ksort($item['payment_methods']);
        }
        unset($item);
        usort($items, static fn (array $a, array $b): int => [$a['date'], $a['currency']] <=> [$b['date'], $b['currency']]);

        return $items;
    }
}
