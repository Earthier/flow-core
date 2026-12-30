<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Identity;

use InvalidArgumentException;

final readonly class TenantContext
{
    public function __construct(
        public string $tenantId,
        public string $userId,
        public string $role,
    ) {
        if (trim($tenantId) === '' || trim($userId) === '' || trim($role) === '') {
            throw new InvalidArgumentException('An authenticated user and active tenant membership are required.');
        }
    }
}
