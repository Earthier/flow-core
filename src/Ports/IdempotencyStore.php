<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Ports;

use BridgeWork\FlowCore\Shared\IdempotencyKey;

interface IdempotencyStore
{
    /**
     * Execute once for a tenant/key/request hash.
     *
     * Implementations must atomically claim the key, persist the result, return
     * the original result for an identical retry, and reject key reuse with a
     * different request hash. The operation and stored result must share a
     * transaction or a documented recovery strategy.
     */
    public function execute(
        string $tenantId,
        IdempotencyKey $key,
        string $requestHash,
        callable $operation,
    ): mixed;
}
