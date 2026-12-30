<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Booking;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * A half-open time interval [start, end). Adjacent intervals do not overlap.
 */
final readonly class TimeRange
{
    public function __construct(
        public DateTimeImmutable $start,
        public DateTimeImmutable $end,
    ) {
        if ($end <= $start) {
            throw new InvalidArgumentException('Time range end must be after its start.');
        }
    }

    public function overlaps(self $other): bool
    {
        return $this->start < $other->end && $other->start < $this->end;
    }

    public function contains(self $other): bool
    {
        return $this->start <= $other->start && $this->end >= $other->end;
    }
}