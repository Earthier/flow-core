<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Booking;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Weekly local-time schedule.
 *
 * Weekday keys use ISO-8601 numbering: Monday=1 through Sunday=7.
 * Each value is a list of [start, end] 24-hour local-time strings.
 * Overnight windows must be split across two weekdays by the caller.
 */
final readonly class WeeklySchedule
{
    /** @var array<int, list<array{0: string, 1: string}>> */
    private array $windows;

    /** @param array<int, list<array{0: string, 1: string}>> $windows */
    public function __construct(array $windows, private string $timezone)
    {
        try {
            new DateTimeZone($timezone);
        } catch (\Throwable $error) {
            throw new InvalidArgumentException('A valid IANA timezone is required.', 0, $error);
        }
        $normalized = [];
        foreach ($windows as $weekday => $dayWindows) {
            if (!is_int($weekday) || $weekday < 1 || $weekday > 7 || !is_array($dayWindows)) {
                throw new InvalidArgumentException('Schedule keys must be ISO weekdays from 1 to 7.');
            }
            $parsed = [];
            foreach ($dayWindows as $window) {
                if (!is_array($window) || count($window) !== 2 || !is_string($window[0] ?? null) || !is_string($window[1] ?? null)) {
                    throw new InvalidArgumentException('Each working window must contain start and end times.');
                }
                $start = $this->minutes($window[0]);
                $end = $this->minutes($window[1]);
                if ($end <= $start) throw new InvalidArgumentException('Working windows must end after they start on the same day.');
                $parsed[] = [$start, $end, $window[0], $window[1]];
            }
            usort($parsed, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
            for ($i = 1, $count = count($parsed); $i < $count; $i++) {
                if ($parsed[$i][0] < $parsed[$i - 1][1]) throw new InvalidArgumentException('Working windows on the same day cannot overlap.');
            }
            $normalized[$weekday] = array_map(static fn (array $item): array => [$item[2], $item[3]], $parsed);
        }
        $this->windows = $normalized;
    }

    /** @return list<TimeRange> */
    public function windowsForDate(DateTimeImmutable $date): array
    {
        $localDate = $date->setTimezone(new DateTimeZone($this->timezone));
        $weekday = (int) $localDate->format('N');
        $day = $localDate->format('Y-m-d');
        $zone = new DateTimeZone($this->timezone);
        $result = [];
        foreach ($this->windows[$weekday] ?? [] as [$start, $end]) {
            $startAt = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $day . ' ' . $start, $zone);
            $endAt = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $day . ' ' . $end, $zone);
            if (!$startAt || !$endAt || $startAt->format('Y-m-d H:i') !== $day . ' ' . $start || $endAt->format('Y-m-d H:i') !== $day . ' ' . $end) {
                throw new InvalidArgumentException('A working time is invalid in the selected timezone/date.');
            }
            $result[] = new TimeRange($startAt, $endAt);
        }
        return $result;
    }

    /** @return array<int, list<array{0: string, 1: string}>> */
    public function windows(): array { return $this->windows; }

    public function timezone(): string { return $this->timezone; }

    /** @return array<int, list<array{0: string, 1: string}>> */
    public function windows(): array
    {
        return $this->windows;
    }

    public function timezone(): string
    {
        return $this->timezone;
    }

    private function minutes(string $time): int
    {
        if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $time)) throw new InvalidArgumentException('Working times must use HH:MM in 24-hour format.');
        [$hour, $minute] = array_map('intval', explode(':', $time));
        return ($hour * 60) + $minute;
    }
}
