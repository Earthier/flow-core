<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Tests\Booking;

use BridgeWork\FlowCore\Booking\BookingAvailability;
use BridgeWork\FlowCore\Booking\TimeRange;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class BookingAvailabilityTest extends TestCase
{
    public function testGeneratesOnlyUnblockedSlotsWithinWorkingHours(): void
    {
        $working = new TimeRange(
            new DateTimeImmutable('2026-12-30 09:00:00 UTC'),
            new DateTimeImmutable('2026-12-30 12:00:00 UTC')
        );
        $blocked = [
            new TimeRange(
                new DateTimeImmutable('2026-12-30 10:30:00 UTC'),
                new DateTimeImmutable('2026-12-30 11:00:00 UTC')
            ),
        ];

        $slots = (new BookingAvailability())->availableStartTimes($working, 3600, 1800, $blocked);

        self::assertSame(
            ['09:00', '09:30', '11:00'],
            array_map(static fn (DateTimeImmutable $slot): string => $slot->format('H:i'), $slots)
        );
    }

    public function testBufferTimeIsIncludedInConflictChecks(): void
    {
        $working = new TimeRange(
            new DateTimeImmutable('2026-12-30 09:00:00 UTC'),
            new DateTimeImmutable('2026-12-30 12:00:00 UTC')
        );
        $blocked = [
            new TimeRange(
                new DateTimeImmutable('2026-12-30 10:30:00 UTC'),
                new DateTimeImmutable('2026-12-30 11:00:00 UTC')
            ),
        ];

        $slots = (new BookingAvailability())->availableStartTimes($working, 3600, 1800, $blocked, 900);

        self::assertSame(['09:00'], array_map(
            static fn (DateTimeImmutable $slot): string => $slot->format('H:i'),
            $slots
        ));
    }

    public function testInvalidDurationIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $working = new TimeRange(
            new DateTimeImmutable('2026-12-30 09:00:00 UTC'),
            new DateTimeImmutable('2026-12-30 12:00:00 UTC')
        );

        (new BookingAvailability())->availableStartTimes($working, 0, 900);
    }
}