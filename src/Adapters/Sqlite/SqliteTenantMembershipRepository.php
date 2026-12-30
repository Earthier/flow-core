<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Adapters\Sqlite;

use BridgeWork\FlowCore\Identity\TenantMembership;
use BridgeWork\FlowCore\Ports\TenantMembershipRepository;
use DateTimeImmutable;
use DateTimeZone;
use PDO;

final class SqliteTenantMembershipRepository implements TenantMembershipRepository
{
    public function __construct(private readonly PDO $connection) {}

    public function findForUserAndTenant(string $userId, string $tenantId): ?TenantMembership
    {
        $statement = $this->connection->prepare('SELECT tenant_id, user_id, role, active FROM tenant_memberships WHERE user_id = :user_id AND tenant_id = :tenant_id');
        $statement->execute(['user_id' => $userId, 'tenant_id' => $tenantId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $this->hydrate($row);
    }

    public function findActiveForUser(string $userId): array
    {
        $statement = $this->connection->prepare('SELECT tenant_id, user_id, role, active FROM tenant_memberships WHERE user_id = :user_id AND active = 1 ORDER BY tenant_id');
        $statement->execute(['user_id' => $userId]);
        $memberships = [];
        while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) { $memberships[] = $this->hydrate($row); }
        return $memberships;
    }

    public function save(TenantMembership $membership): TenantMembership
    {
        $now = self::toMicroseconds(new DateTimeImmutable('now', new DateTimeZone('UTC')));
        $statement = $this->connection->prepare('INSERT INTO tenant_memberships (tenant_id, user_id, role, active, created_at, updated_at) VALUES (:tenant_id, :user_id, :role, :active, :created_at, :updated_at) ON CONFLICT (tenant_id, user_id) DO UPDATE SET role = excluded.role, active = excluded.active, updated_at = excluded.updated_at');
        $statement->execute(['tenant_id' => $membership->tenantId, 'user_id' => $membership->userId, 'role' => $membership->role, 'active' => $membership->active ? 1 : 0, 'created_at' => $now, 'updated_at' => $now]);
        return $membership;
    }

    private function hydrate(array $row): TenantMembership
    {
        return new TenantMembership((string) $row['tenant_id'], (string) $row['user_id'], (string) $row['role'], (int) $row['active'] === 1);
    }

    private static function toMicroseconds(DateTimeImmutable $dateTime): int
    {
        return $dateTime->getTimestamp() * 1_000_000 + (int) $dateTime->format('u');
    }
}
