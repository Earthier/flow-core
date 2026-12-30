<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Ports;

use BridgeWork\FlowCore\Cashier\CashRegisterSession;

interface CashRegisterSessionRepository
{
    public function findForTenant(string $tenantId, string $sessionId): ?CashRegisterSession;

    /** Must enforce at most one open session per tenant/register in the database. */
    public function findOpenForRegister(string $tenantId, string $registerId): ?CashRegisterSession;

    /**
     * Saves a new session at version 1 or updates an existing session using its
     * current version as the optimistic-lock precondition. Returns the saved
     * aggregate with its incremented version.
     *
     * @throws \\BridgeWork\\FlowCore\\Adapters\\Pdo\\ConcurrencyException
     */
    public function saveForTenant(string $tenantId, CashRegisterSession $session): CashRegisterSession;
}
