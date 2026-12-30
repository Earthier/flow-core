<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Ports;

use BridgeWork\FlowCore\Visit\Visit;

interface VisitRepository
{
    public function findForTenant(string $tenantId, string $visitId): ?Visit;

    public function findForAppointment(string $tenantId, string $appointmentId): ?Visit;

    /** Persist inside the caller's transaction with optimistic locking. */
    public function saveForTenant(string $tenantId, Visit $visit): Visit;
}
