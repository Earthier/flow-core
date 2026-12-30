<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Ports;

use BridgeWork\FlowCore\Cashier\CapturedPayment;
use BridgeWork\FlowCore\Shared\Money;

interface PaymentRepository
{
    public function findForTenant(string $tenantId, string $paymentId): ?CapturedPayment;

    public function findByReference(string $tenantId, string $reference): ?CapturedPayment;

    /** @return list<CapturedPayment> */
    public function findForVisit(string $tenantId, string $visitId): array;

    public function totalCapturedForVisit(string $tenantId, string $visitId, string $currency): Money;

    /** Captured payments are append-only; duplicate references must be rejected. */
    public function saveForTenant(string $tenantId, CapturedPayment $payment): CapturedPayment;
}
