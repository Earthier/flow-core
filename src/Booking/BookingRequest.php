<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Booking;

use BridgeWork\FlowCore\Catalog\ServiceDefinition;
use BridgeWork\FlowCore\Shared\Money;
use DateTimeImmutable;
use InvalidArgumentException;

/** Validated booking intent; it does not reserve a slot or persist a record. */
final readonly class BookingRequest
{
    private function __construct(
        public string $customerId,
        public string $serviceId,
        public ?string $staffId,
        public TimeRange $requestedTime,
        public Money $quotedPrice,
    ) {
    }

    public static function forService(
        string $customerId,
        ServiceDefinition $service,
        ?string $staffId,
        DateTimeImmutable $startsAt,
        ?Money $quotedPrice = null,
    ): self {
        if (trim($customerId) === '') {
            throw new InvalidArgumentException('Customer ID is required.');
        }
        if ($staffId !== null && trim($staffId) === '') {
            throw new InvalidArgumentException('Staff ID must be null or a non-empty identifier.');
        }
        if (!$service->active) {
            throw new InvalidArgumentException('An inactive service cannot be booked.');
        }

        $price = $quotedPrice ?? $service->basePrice;
        if ($price->currency !== $service->basePrice->currency || $price->isNegative()) {
            throw new InvalidArgumentException('Quoted price must be non-negative and use the service currency.');
        }

        try {
            $endsAt = $startsAt->modify(sprintf('+%d seconds', $service->durationSeconds));
        } catch (\Throwable $error) {
            throw new InvalidArgumentException('Requested booking time exceeds the supported date range.', 0, $error);
        }
        if ($endsAt <= $startsAt) {
            throw new InvalidArgumentException('Requested booking duration is invalid.');
        }

        return new self(
            trim($customerId),
            $service->id,
            $staffId === null ? null : trim($staffId),
            new TimeRange($startsAt, $endsAt),
            $price,
        );
    }
}
