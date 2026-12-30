<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Booking;

use DomainException;

final class BookingLifecycle
{
    /** @var array<string, list<BookingStatus>> */
    private const TRANSITIONS = [
        'pending' => [BookingStatus::Confirmed, BookingStatus::Cancelled],
        'confirmed' => [BookingStatus::CheckedIn, BookingStatus::Cancelled, BookingStatus::NoShow],
        'checked_in' => [BookingStatus::InService, BookingStatus::Cancelled],
        'in_service' => [BookingStatus::Completed],
        'completed' => [],
        'cancelled' => [],
        'no_show' => [],
    ];

    public function canTransition(BookingStatus $from, BookingStatus $to): bool
    {
        return in_array($to, self::TRANSITIONS[$from->value], true);
    }

    public function transition(BookingStatus $from, BookingStatus $to): BookingStatus
    {
        if (!$this->canTransition($from, $to)) {
            throw new DomainException(sprintf(
                'Invalid booking transition: %s -> %s.',
                $from->value,
                $to->value
            ));
        }

        return $to;
    }

    /** @return list<BookingStatus> */
    public function allowedNextStatuses(BookingStatus $from): array
    {
        return self::TRANSITIONS[$from->value];
    }
}