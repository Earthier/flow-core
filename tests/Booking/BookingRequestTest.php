<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Tests\Booking;

use BridgeWork\FlowCore\Booking\BookingRequest;
use BridgeWork\FlowCore\Catalog\ServiceDefinition;
use BridgeWork\FlowCore\Shared\Money;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class BookingRequestTest extends TestCase
{
    public function testCreatesRequestUsingServiceDurationAndDefaultPrice(): void
    {
        $service = new ServiceDefinition('svc-1', 'Consultation', 1800, new Money(2500, 'USD'), 300);
        $request = BookingRequest::forService(
            'customer-1',
            $service,
            'staff-1',
            new DateTimeImmutable('2026-12-30T09:00:00+02:00')
        );

        self::assertSame('10:00', $request->requestedTime->end->format('H:i'));
        self::assertSame(2500, $request->quotedPrice->minor);
    }

    public function testRejectsInactiveService(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $service = new ServiceDefinition('svc-1', 'Consultation', 1800, new Money(2500, 'USD'), 0, false);
        BookingRequest::forService('customer-1', $service, null, new DateTimeImmutable());
    }

    public function testRejectsDifferentCurrencyQuote(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $service = new ServiceDefinition('svc-1', 'Consultation', 1800, new Money(2500, 'USD'));
        BookingRequest::forService(
            'customer-1',
            $service,
            null,
            new DateTimeImmutable(),
            new Money(2500, 'EUR')
        );
    }
}
