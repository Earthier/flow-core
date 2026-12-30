<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Tests\Booking;

use BridgeWork\FlowCore\Booking\StaffSchedule;
use BridgeWork\FlowCore\Booking\WeeklySchedule;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class StaffScheduleTest extends TestCase
{
    public function testGeneratesStaffSlotsAcrossConfiguredWorkingWindows(): void
    {
        $schedule = new StaffSchedule(
            'staff-1',
            new WeeklySchedule([3 => [['09:00', '11:00'], ['13:00', '15:00']]], 'UTC')
        );

        $slots = $schedule->availableStartTimes(
            new DateTimeImmutable('2026-12-30T00:00:00Z'),
            3600,
            3600,
        );

        self::assertSame(['09:00', '10:00', '13:00', '14:00'], array_map(static fn (DateTimeImmutable $slot): string => $slot->format('H:i'), $slots));
    }
}
