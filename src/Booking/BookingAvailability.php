<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Booking;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Generates candidate start times within one working interval.
 *
 * Existing appointments and blocked periods must be supplied as TimeRange
 * instances by the application/repository layer. This class does not query data.
 */
final class BookingAvailability
{
    /**
     * @param list<TimeRange> $blockedRanges Existing appointments, breaks, or holds.
     * @return list<DateTimeImmutable>
     */
    public function availableStartTimes(
        TimeRange $workingHours,
        int $durationSeconds,
        int $stepSeconds,
        array $blockedRanges = [],
        int $bufferSeconds = 0,
    ): array {
        if ($durationSeconds <= 0 || $stepSeconds <= 0 || $bufferSeconds < 0) {
            throw new InvalidArgumentException('Duration and step must be positive; buffer cannot be negative.');
        }

        foreach ($blockedRanges as $blockedRange) {
            if (!$blockedRange instanceof TimeRange) {
                throw new InvalidArgumentException('Blocked ranges must contain only TimeRange values.');
            }
        }

        if ($durationSeconds > PHP_INT_MAX - $bufferSeconds) {
            throw new InvalidArgumentException('Occupied duration exceeds the supported range.');
        }

        $occupiedSeconds = $durationSeconds + $bufferSeconds;
        if ($occupiedSeconds <= 0) {
            throw new InvalidArgumentException('Occupied duration is invalid.');
        }

        $available = [];
        $candidateStart = $workingHours->start;

        while (true) {
            $remainingSeconds = $workingHours->end->getTimestamp() - $candidateStart->getTimestamp();
            if ($remainingSeconds < $occupiedSeconds) {
                break;
            }

            $candidateEnd = $this->addSeconds($candidateStart, $occupiedSeconds);
            if ($candidateEnd > $workingHours->end) {
                break;
            }

            $candidate = new TimeRange($candidateStart, $candidateEnd);
            $isBlocked = false;

            foreach ($blockedRanges as $blockedRange) {
                if ($candidate->overlaps($blockedRange)) {
                    $isBlocked = true;
                    break;
                }
            }

            if (!$isBlocked) {
                $available[] = $candidateStart;
            }

            if ($stepSeconds > $workingHours->end->getTimestamp() - $candidateStart->getTimestamp()) {
                break;
            }

            $nextStart = $this->addSeconds($candidateStart, $stepSeconds);
            if ($nextStart <= $candidateStart) {
                throw new InvalidArgumentException('Slot step did not advance the candidate time.');
            }
            $candidateStart = $nextStart;
        }

        return $available;
    }

    private function addSeconds(\DateTimeImmutable $dateTime, int $seconds): \DateTimeImmutable
    {
        try {
            $result = $dateTime->modify(sprintf('+%d seconds', $seconds));
        } catch (\Throwable $error) {
            throw new InvalidArgumentException('Time calculation exceeded the supported date range.', 0, $error);
        }

        if ($result <= $dateTime) {
            throw new InvalidArgumentException('Time calculation did not advance.');
        }

        return $result;
    }
}