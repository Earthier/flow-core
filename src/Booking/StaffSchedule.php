<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Booking;

use DateTimeImmutable;
use InvalidArgumentException;

final readonly class StaffSchedule
{
    public function __construct(
        public string $staffId,
        public WeeklySchedule $weeklySchedule,
    ) {
        if (trim($staffId) === '') {
            throw new InvalidArgumentException('Staff ID is required.');
        }
    }

    /**
     * @param list<TimeRange> $blockedRanges Existing bookings, breaks, and time off.
     * @return list<DateTimeImmutable>
     */
    public function availableStartTimes(
        DateTimeImmutable $date,
        int $serviceDurationSeconds,
        int $stepSeconds,
        array $blockedRanges = [],
        int $bufferSeconds = 0,
    ): array {
        $availability = new BookingAvailability();
        $slots = [];

        foreach ($this->weeklySchedule->windowsForDate($date) as $window) {
            foreach ($availability->availableStartTimes(
                $window,
                $serviceDurationSeconds,
                $stepSeconds,
                $blockedRanges,
                $bufferSeconds,
            ) as $slot) {
                $slots[$slot->format('U')] = $slot;
            }
        }

        ksort($slots, SORT_NUMERIC);

        return array_values($slots);
    }
}
