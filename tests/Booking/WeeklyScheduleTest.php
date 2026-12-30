<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Tests\Booking;

use BridgeWork\FlowCore\Booking\WeeklySchedule;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class WeeklyScheduleTest extends TestCase
{
    public function testReturnsWindowsInConfiguredTimezone(): void
    {
        $schedule = new WeeklySchedule([1 => [['09:00', '12:00'], ['13:00', '17:00']]], 'Africa/Cairo');
        $windows = $schedule->windowsForDate(new DateTimeImmutable('2026-12-28T00:00:00Z'));

        self::assertCount(2, $windows);
        self::assertSame('Africa/Cairo', $windows[0]->start->getTimezone()->getName());
        self::assertSame('09:00', $windows[0]->start->format('H:i'));
        self::assertSame('17:00', $windows[1]->end->format('H:i'));
    }

    public function testRejectsOverlappingWindows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new WeeklySchedule([1 => [['09:00', '12:00'], ['11:30', '13:00']]], 'UTC');
    }

    public function testReturnsNoWindowsForClosedDay(): void
    {
        $schedule = new WeeklySchedule([1 => [['09:00', '12:00']]], 'UTC');
        self::assertSame([], $schedule->windowsForDate(new DateTimeImmutable('2026-12-29T10:00:00Z')));
    }
}
