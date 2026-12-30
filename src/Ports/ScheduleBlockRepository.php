<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Ports;

use BridgeWork\FlowCore\Booking\ScheduleBlock;
use BridgeWork\FlowCore\Booking\TimeRange;

interface ScheduleBlockRepository
{
    public function saveForTenant(string $tenantId, ScheduleBlock $block): void;

    /**
     * Return tenant-wide closures and, when a staff ID is supplied, that
     * staff member's time-off blocks that overlap the requested interval.
     *
     * @return list<ScheduleBlock>
     */
    public function findOverlappingForTenant(string $tenantId, ?string $staffId, TimeRange $requestedTime): array;

    public function deleteForTenant(string $tenantId, string $blockId): bool;
}
