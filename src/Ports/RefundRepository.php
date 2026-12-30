<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Ports;

use BridgeWork\FlowCore\Cashier\Refund;
use BridgeWork\FlowCore\Shared\Money;

interface RefundRepository
{
    /** @return list<Refund> */
    public function findForPayment(string $tenantId, string $paymentId): array;

    public function totalRefundedForPayment(string $tenantId, string $paymentId, string $currency): Money;

    /** Refunds are append-only; the database must enforce cumulative refund bounds. */
    public function saveForTenant(string $tenantId, string $paymentId, Refund $refund, string $actorId): Refund;
}
