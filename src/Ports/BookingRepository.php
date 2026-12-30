<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Ports;

use BridgeWork\FlowCore\Booking\Appointment;
use BridgeWork\FlowCore\Booking\TimeRange;

interface BookingRepository
{
    public function findForTenant(string $tenantId, string $appointmentId): ?Appointment;

    /**
     * Return appointments that conflict with the requested interval.
     *
     * Implementations must scope every query by tenant and exclude terminal
     * appointments according to the host application's booking policy.
     *
     * @return list<Appointment>
     */
    public function findConflictsForStaff(
        string $tenantId,
        string $staffId,
        TimeRange $requestedTime,
        ?string $excludeAppointmentId = null,
    ): array;

    /** Persist inside the caller's transaction with optimistic locking. */
    public function saveForTenant(string $tenantId, Appointment $appointment): Appointment;
}
