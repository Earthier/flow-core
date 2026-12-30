<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Identity;

use InvalidArgumentException;

final readonly class TenantMembership
{
    public function __construct(
        public string $tenantId,
        public string $userId,
        public string $role,
        public bool $active = true,
    ) {
        if (trim($tenantId) === '' || trim($userId) === '' || trim($role) === '') {
            throw new InvalidArgumentException('Tenant, user, and role are required for membership.');
        }
    }
}
