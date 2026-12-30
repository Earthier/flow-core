<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Ports;

use BridgeWork\FlowCore\Cashier\CashRegisterSession;

interface CashRegisterSessionRepository
{
    public function findForTenant(string $tenantId, string $sessionId): ?CashRegisterSession;

    /** Must enforce at most one open session per tenant/register in the database. */
    public function findOpenForRegister(string $tenantId, string $registerId): ?CashRegisterSession;

    /** Persist with optimistic locking or an equivalent concurrency control. */
    public function saveForTenant(string $tenantId, CashRegisterSession $session): void;
}
