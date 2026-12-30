<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Tests\Booking;

use BridgeWork\FlowCore\Booking\BookingLifecycle;
use BridgeWork\FlowCore\Booking\BookingStatus;
use DomainException;
use PHPUnit\Framework\TestCase;

final class BookingLifecycleTest extends TestCase
{
    public function testConfirmedBookingCanBeCheckedIn(): void
    {
        $lifecycle = new BookingLifecycle();

        self::assertSame(
            BookingStatus::CheckedIn,
            $lifecycle->transition(BookingStatus::Confirmed, BookingStatus::CheckedIn)
        );
    }

    public function testCompletedBookingCannotBeReopened(): void
    {
        $this->expectException(DomainException::class);

        (new BookingLifecycle())->transition(BookingStatus::Completed, BookingStatus::Confirmed);
    }
}