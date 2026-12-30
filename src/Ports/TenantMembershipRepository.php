<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Ports;

use BridgeWork\FlowCore\Identity\TenantMembership;

interface TenantMembershipRepository
{
    public function findForUserAndTenant(string $userId, string $tenantId): ?TenantMembership;

    /** @return list<TenantMembership> */
    public function findActiveForUser(string $userId): array;

    public function save(TenantMembership $membership): TenantMembership;
}
