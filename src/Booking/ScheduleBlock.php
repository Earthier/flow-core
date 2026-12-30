<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Booking;

use InvalidArgumentException;

/**
 * A one-off business closure or staff-specific time-off interval.
 *
 * A null staffId represents a tenant-wide closure. A non-null staffId blocks
 * only that staff member. Intervals use the same half-open semantics as TimeRange.
 */
final readonly class ScheduleBlock
{
    public function __construct(
        public string $id,
        public ?string $staffId,
        public TimeRange $timeRange,
        public string $reason,
    ) {
        if (trim($id) === '' || trim($reason) === '') {
            throw new InvalidArgumentException('Schedule block ID and reason are required.');
        }
        if ($staffId !== null && trim($staffId) === '') {
            throw new InvalidArgumentException('Staff ID must be null or a non-empty identifier.');
        }
    }
}
