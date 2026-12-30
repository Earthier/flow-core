<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Tests\Http;

use BridgeWork\FlowCore\Application\ResourceQueryService;
use BridgeWork\FlowCore\Authorization\CapabilityPolicy;
use BridgeWork\FlowCore\Booking\Appointment;
use BridgeWork\FlowCore\Booking\BookingStatus;
use BridgeWork\FlowCore\Booking\TimeRange;
use BridgeWork\FlowCore\Http\HttpRequest;
use BridgeWork\FlowCore\Http\ResourceQueryController;
use BridgeWork\FlowCore\Identity\TenantContext;
use BridgeWork\FlowCore\Ports\BookingRepository;
use BridgeWork\FlowCore\Ports\VisitRepository;
use BridgeWork\FlowCore\Shared\Money;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class ResourceQueryControllerTest extends TestCase
{
    public function testReturnsTenantScopedBookingAsJson(): void
    {
        $booking = new Appointment(
            'booking-a', 'customer-a', 'service-a', null,
            new TimeRange(new DateTimeImmutable('2026-12-30T09:00:00Z'), new DateTimeImmutable('2026-12-30T09:30:00Z')),
            new Money(2500, 'EGP'), BookingStatus::Confirmed
        );
        $bookings = $this->createMock(BookingRepository::class);
        $bookings->method('findForTenant')->with('tenant-a', 'booking-a')->willReturn($booking);
        $queries = new ResourceQueryService(
            $bookings,
            $this->createMock(VisitRepository::class),
            new CapabilityPolicy(['manager' => ['booking.read']])
        );
        $response = (new ResourceQueryController($queries))->handle(
            new HttpRequest('GET', '/api/v1/bookings/booking-a'),
            new TenantContext('tenant-a', 'manager-a', 'manager')
        );

        self::assertSame(200, $response->status);
        self::assertStringContainsString('"id":"booking-a"', $response->body);
        self::assertStringContainsString('"quoted_price_minor":2500', $response->body);
    }

    public function testReturns404ForUnknownBooking(): void
    {
        $bookings = $this->createMock(BookingRepository::class);
        $bookings->method('findForTenant')->willReturn(null);
        $queries = new ResourceQueryService(
            $bookings,
            $this->createMock(VisitRepository::class),
            new CapabilityPolicy(['manager' => ['booking.read']])
        );
        $response = (new ResourceQueryController($queries))->handle(
            new HttpRequest('GET', '/api/v1/bookings/not-found'),
            new TenantContext('tenant-a', 'manager-a', 'manager')
        );

        self::assertSame(404, $response->status);
    }

    public function testRejectsNonGetMethods(): void
    {
        $queries = new ResourceQueryService(
            $this->createMock(BookingRepository::class),
            $this->createMock(VisitRepository::class),
            new CapabilityPolicy([])
        );
        $response = (new ResourceQueryController($queries))->handle(
            new HttpRequest('POST', '/api/v1/bookings/booking-a'),
            new TenantContext('tenant-a', 'manager-a', 'manager')
        );

        self::assertSame(405, $response->status);
        self::assertSame('GET', $response->headers['Allow']);
    }

    public function testReturns403WhenReadCapabilityIsMissing(): void
    {
        $queries = new ResourceQueryService(
            $this->createMock(BookingRepository::class),
            $this->createMock(VisitRepository::class),
            new CapabilityPolicy(['reception' => []])
        );
        $response = (new ResourceQueryController($queries))->handle(
            new HttpRequest('GET', '/api/v1/visits/visit-a'),
            new TenantContext('tenant-a', 'reception-a', 'reception')
        );

        self::assertSame(403, $response->status);
    }
}
