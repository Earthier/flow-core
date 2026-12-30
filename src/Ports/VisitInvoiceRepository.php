<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Ports;

use BridgeWork\FlowCore\Cashier\VisitInvoice;

interface VisitInvoiceRepository
{
    public function findForVisit(string $tenantId, string $visitId): ?VisitInvoice;

    /** Finalized visit invoices are append-only and unique per tenant/visit. */
    public function saveForTenant(string $tenantId, VisitInvoice $invoice): VisitInvoice;
}
