<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Booking;

use BridgeWork\FlowCore\Shared\Money;
use DomainException;
use InvalidArgumentException;

final readonly class Appointment
{
    public function __construct(
        public string $id,
        public string $customerId,
        public string $serviceId,
        public ?string $staffId,
        public TimeRange $scheduledTime,
        public Money $quotedPrice,
        public BookingStatus $status = BookingStatus::Pending,
        public int $version = 1,
    ) {
        if (trim($id) === '' || trim($customerId) === '' || trim($serviceId) === '') {
            throw new InvalidArgumentException('Appointment, customer, and service IDs are required.');
        }
        if ($staffId !== null && trim($staffId) === '') {
            throw new InvalidArgumentException('Staff ID must be null or non-empty.');
        }
        if ($version < 1) {
            throw new InvalidArgumentException('Appointment version must be positive.');
        }
        if ($quotedPrice->isNegative()) {
            throw new InvalidArgumentException('Appointment price cannot be negative.');
        }
    }

    public static function fromRequest(string $appointmentId, BookingRequest $request): self
    {
        return new self(
            $appointmentId,
            $request->customerId,
            $request->serviceId,
            $request->staffId,
            $request->requestedTime,
            $request->quotedPrice,
        );
    }

    public function transitionTo(BookingStatus $next): self
    {
        (new BookingLifecycle())->transition($this->status, $next);

        return new self(
            $this->id,
            $this->customerId,
            $this->serviceId,
            $this->staffId,
            $this->scheduledTime,
            $this->quotedPrice,
            $next,
            $this->version,
        );
    }

    public function reschedule(TimeRange $newTime): self
    {
        if (!in_array($this->status, [BookingStatus::Pending, BookingStatus::Confirmed], true)) {
            throw new DomainException('Only pending or confirmed appointments can be rescheduled.');
        }
        $originalDuration = $this->durationMicroseconds($this->scheduledTime);
        $newDuration = $this->durationMicroseconds($newTime);
        if ($newDuration !== $originalDuration) {
            throw new InvalidArgumentException('Rescheduling must preserve the appointment duration.');
        }

        return new self(
            $this->id,
            $this->customerId,
            $this->serviceId,
            $this->staffId,
            $newTime,
            $this->quotedPrice,
            $this->status,
            $this->version,
        );
    }

    public function withVersion(int $version): self
    {
        return new self(
            $this->id,
            $this->customerId,
            $this->serviceId,
            $this->staffId,
            $this->scheduledTime,
            $this->quotedPrice,
            $this->status,
            $version
        );
    }

    private function durationMicroseconds(TimeRange $range): int
    {
        $wholeSeconds = $range->end->getTimestamp() - $range->start->getTimestamp();
        $fractionalMicroseconds = (int) $range->end->format('u') - (int) $range->start->format('u');

        return ($wholeSeconds * 1_000_000) + $fractionalMicroseconds;
    }
}
