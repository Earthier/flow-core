<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Adapters\Sqlite;

use BridgeWork\FlowCore\Ports\ResourceListRepository;
use PDO;

final readonly class SqliteResourceListRepository implements ResourceListRepository
{
    public function __construct(private PDO $connection) {}

    public function listBookings(string $tenantId, ?string $status, int $limit, int $offset): array
    {
        [$where, $parameters] = $this->filters($tenantId, $status);
        $count = $this->connection->prepare("SELECT COUNT(*) FROM appointments WHERE {$where}");
        $count->execute($parameters);
        $total = (int) $count->fetchColumn();

        $query = $this->connection->prepare(
            "SELECT id, customer_id, service_id, staff_id, starts_at, ends_at, price_minor, currency, status, version
             FROM appointments WHERE {$where}
             ORDER BY starts_at DESC, id DESC LIMIT :limit OFFSET :offset"
        );
        $this->bindAndExecute($query, $parameters, $limit, $offset);

        return ['items' => $query->fetchAll(PDO::FETCH_ASSOC), 'total' => $total];
    }

    public function listVisits(string $tenantId, ?string $status, int $limit, int $offset): array
    {
        [$where, $parameters] = $this->filters($tenantId, $status);
        $count = $this->connection->prepare("SELECT COUNT(*) FROM visits WHERE {$where}");
        $count->execute($parameters);
        $total = (int) $count->fetchColumn();

        $query = $this->connection->prepare(
            "SELECT id, appointment_id, customer_id, status, checked_in_at, service_started_at,
                    service_completed_at, awaiting_payment_at, completed_at, voided_at, version
             FROM visits WHERE {$where}
             ORDER BY checked_in_at DESC, id DESC LIMIT :limit OFFSET :offset"
        );
        $this->bindAndExecute($query, $parameters, $limit, $offset);

        return ['items' => $query->fetchAll(PDO::FETCH_ASSOC), 'total' => $total];
    }

    /** @return array{0:string,1:array<string,string>} */
    private function filters(string $tenantId, ?string $status): array
    {
        $where = 'tenant_id = :tenant_id';
        $parameters = ['tenant_id' => $tenantId];
        if ($status !== null) {
            $where .= ' AND status = :status';
            $parameters['status'] = $status;
        }
        return [$where, $parameters];
    }

    /** @param array<string,string> $parameters */
    private function bindAndExecute(\PDOStatement $query, array $parameters, int $limit, int $offset): void
    {
        foreach ($parameters as $key => $value) {
            $query->bindValue(':' . $key, $value, PDO::PARAM_STR);
        }
        $query->bindValue(':limit', $limit, PDO::PARAM_INT);
        $query->bindValue(':offset', $offset, PDO::PARAM_INT);
        $query->execute();
    }
}
