<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Adapters\Sqlite;

use BridgeWork\FlowCore\Ports\RegisterSessionReportRepository;
use PDO;

final readonly class SqliteRegisterSessionReportRepository implements RegisterSessionReportRepository
{
    public function __construct(private PDO $connection) {}

    public function sessionSummary(string $tenantId, int $fromMicros, int $toMicros, int $limit, int $offset): array
    {
        $count = $this->connection->prepare(
            'SELECT COUNT(*) FROM register_sessions
             WHERE tenant_id = :tenant_id AND opened_at >= :from_at AND opened_at < :to_at'
        );
        $count->execute(['tenant_id' => $tenantId, 'from_at' => $fromMicros, 'to_at' => $toMicros]);
        $total = (int) $count->fetchColumn();

        $sessions = $this->connection->prepare(
            'SELECT id, register_id, opened_by, opened_at, opening_float_minor, currency,
                    closed_at, closed_by, counted_balance_minor
             FROM register_sessions
             WHERE tenant_id = :tenant_id AND opened_at >= :from_at AND opened_at < :to_at
             ORDER BY opened_at DESC, id DESC LIMIT :limit OFFSET :offset'
        );
        $sessions->bindValue(':tenant_id', $tenantId);
        $sessions->bindValue(':from_at', $fromMicros, PDO::PARAM_INT);
        $sessions->bindValue(':to_at', $toMicros, PDO::PARAM_INT);
        $sessions->bindValue(':limit', $limit, PDO::PARAM_INT);
        $sessions->bindValue(':offset', $offset, PDO::PARAM_INT);
        $sessions->execute();
        $items = $sessions->fetchAll(PDO::FETCH_ASSOC);
        if ($items === []) {
            return ['total' => $total, 'items' => []];
        }

        $placeholders = [];
        $parameters = ['tenant_id' => $tenantId];
        foreach ($items as $index => $item) {
            $name = 'session_' . $index;
            $placeholders[] = ':' . $name;
            $parameters[$name] = (string) $item['id'];
        }
        $movementQuery = $this->connection->prepare(
            'SELECT session_id, movement_type, COUNT(*) AS movement_count,
                    SUM(amount_minor) AS amount_minor,
                    SUM(CASE
                        WHEN movement_type IN (\'cash_sale\', \'paid_in\') THEN amount_minor
                        WHEN movement_type IN (\'cash_refund\', \'cash_expense\', \'paid_out\') THEN -amount_minor
                        ELSE amount_minor
                    END) AS drawer_effect_minor
             FROM register_movements
             WHERE tenant_id = :tenant_id AND session_id IN (' . implode(',', $placeholders) . ')
             GROUP BY session_id, movement_type'
        );
        $movementQuery->execute($parameters);
        $movements = [];
        while (($movement = $movementQuery->fetch(PDO::FETCH_ASSOC)) !== false) {
            $movements[(string) $movement['session_id']][] = [
                'type' => (string) $movement['movement_type'],
                'count' => (int) $movement['movement_count'],
                'amount_minor' => (int) $movement['amount_minor'],
                'drawer_effect_minor' => (int) $movement['drawer_effect_minor'],
            ];
        }

        foreach ($items as &$item) {
            $id = (string) $item['id'];
            $opening = (int) $item['opening_float_minor'];
            $movementRows = $movements[$id] ?? [];
            $expected = $opening + array_sum(array_column($movementRows, 'drawer_effect_minor'));
            $counted = $item['counted_balance_minor'] === null ? null : (int) $item['counted_balance_minor'];
            $item = [
                'id' => $id,
                'register_id' => (string) $item['register_id'],
                'opened_by' => (string) $item['opened_by'],
                'opened_at' => (int) $item['opened_at'],
                'closed_at' => $item['closed_at'] === null ? null : (int) $item['closed_at'],
                'closed_by' => $item['closed_by'] === null ? null : (string) $item['closed_by'],
                'currency' => (string) $item['currency'],
                'opening_float_minor' => $opening,
                'expected_balance_minor' => $expected,
                'counted_balance_minor' => $counted,
                'variance_minor' => $counted === null ? null : $counted - $expected,
                'movement_count' => array_sum(array_column($movementRows, 'count')),
                'movement_breakdown' => $movementRows,
            ];
        }
        unset($item);

        return ['total' => $total, 'items' => $items];
    }
}
