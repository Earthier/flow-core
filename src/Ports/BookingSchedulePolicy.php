<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Ports;

use BridgeWork\FlowCore\Booking\TimeRange;
use DomainException;

interface BookingSchedulePolicy
{
    /**
     * Validate current tenant business hours, staff schedule, holidays, breaks,
     * and blocked periods for the requested interval.
     *
     * Implementations must derive tenant policy from trusted tenant context.
     * Throw DomainException when the requested interval is not bookable.
     */
    public function assertBookable(string $tenantId, ?string $staffId, TimeRange $requestedTime): void;
}
