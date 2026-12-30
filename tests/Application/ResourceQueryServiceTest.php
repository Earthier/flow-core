<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Tests\Application;

use BridgeWork\FlowCore\Application\ResourceQueryService;
use BridgeWork\FlowCore\Authorization\AuthorizationException;
use BridgeWork\FlowCore\Authorization\CapabilityPolicy;
use BridgeWork\FlowCore\Booking\Appointment;
use BridgeWork\FlowCore\Booking\BookingStatus;
use BridgeWork\FlowCore\Booking\TimeRange;
use BridgeWork\FlowCore\Ports\BookingRepository;
use BridgeWork\FlowCore\Ports\VisitRepository;
use BridgeWork\FlowCore\Shared\Money;
use BridgeWork\FlowCore\Visit\Visit;
use BridgeWork\FlowCore\Visit\VisitStatus;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class ResourceQueryServiceTest extends TestCase
{
    public function testBookingLookupIsTenantScopedAndRequiresBookingReadCapability(): void
    {
        $booking = new Appointment(
            'booking-a', 'customer-a', 'service-a', null,
            new TimeRange(new DateTimeImmutable('2026-12-30T09:00:00Z'), new DateTimeImmutable('2026-12-30T09:30:00Z')),
            new Money(2500, 'EGP'), BookingStatus::Confirmed
        );
        $bookings = $this->createMock(BookingRepository::class);
        $bookings->expects(self::once())->method('findForTenant')->with('tenant-a', 'booking-a')->willReturn($booking);
        $visits = $this->createMock(VisitRepository::class);
        $service = new ResourceQueryService($bookings, $visits, new CapabilityPolicy(['manager' => ['booking.read']]));

        self::assertSame($booking, $service->findBooking('tenant-a', 'manager-a', 'manager', 'booking-a'));
    }

    public function testBookingLookupRejectsUnauthorizedRoleBeforeRepositoryAccess(): void
    {
        $bookings = $this->createMock(BookingRepository::class);
        $bookings->expects(self::never())->method('findForTenant');
        $service = new ResourceQueryService(
            $bookings,
            $this->createMock(VisitRepository::class),
            new CapabilityPolicy(['reception' => []])
        );

        $this->expectException(AuthorizationException::class);
        $service->findBooking('tenant-a', 'user-a', 'reception', 'booking-a');
    }

    public function testVisitLookupIsTenantScopedAndRequiresVisitReadCapability(): void
    {
        $visit = Visit::reconstitute(
            'visit-a', 'booking-a', 'customer-a', VisitStatus::CheckedIn,
            new DateTimeImmutable('2026-12-30T09:00:00Z'),
            null, null, null, null, null, 1
        );
        $visits = $this->createMock(VisitRepository::class);
        $visits->expects(self::once())->method('findForTenant')->with('tenant-a', 'visit-a')->willReturn($visit);
        $service = new ResourceQueryService(
            $this->createMock(BookingRepository::class),
            $visits,
            new CapabilityPolicy(['manager' => ['visit.read']])
        );

        self::assertSame($visit, $service->findVisit('tenant-a', 'manager-a', 'manager', 'visit-a'));
    }

    public function testMissingResourceReturnsNullWithoutCrossTenantLookup(): void
    {
        $bookings = $this->createMock(BookingRepository::class);
        $bookings->expects(self::once())->method('findForTenant')->with('tenant-b', 'booking-a')->willReturn(null);
        $service = new ResourceQueryService(
            $bookings,
            $this->createMock(VisitRepository::class),
            new CapabilityPolicy(['manager' => ['booking.read']])
        );

        self::assertNull($service->findBooking('tenant-b', 'manager-b', 'manager', 'booking-a'));
    }
}
