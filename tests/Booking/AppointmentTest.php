<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Tests\Booking;

use BridgeWork\FlowCore\Booking\Appointment;
use BridgeWork\FlowCore\Booking\BookingRequest;
use BridgeWork\FlowCore\Booking\BookingStatus;
use BridgeWork\FlowCore\Catalog\ServiceDefinition;
use BridgeWork\FlowCore\Shared\Money;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class AppointmentTest extends TestCase
{
    public function testCreatesAndConfirmsAppointmentFromRequest(): void
    {
        $service = new ServiceDefinition('svc-1', 'Consultation', 1800, new Money(2500, 'EGP'));
        $request = BookingRequest::forService('customer-1', $service, 'staff-1', new DateTimeImmutable('2026-12-30T09:00:00+02:00'));
        $appointment = Appointment::fromRequest('appt-1', $request);
        $confirmed = $appointment->transitionTo(BookingStatus::Confirmed);

        self::assertSame(BookingStatus::Pending, $appointment->status);
        self::assertSame(BookingStatus::Confirmed, $confirmed->status);
    }

    public function testCompletedAppointmentCannotBeRescheduled(): void
    {
        $service = new ServiceDefinition('svc-1', 'Consultation', 1800, new Money(2500, 'EGP'));
        $request = BookingRequest::forService('customer-1', $service, null, new DateTimeImmutable('2026-12-30T09:00:00+02:00'));
        $appointment = Appointment::fromRequest('appt-1', $request)
            ->transitionTo(BookingStatus::Confirmed)
            ->transitionTo(BookingStatus::CheckedIn)
            ->transitionTo(BookingStatus::InService)
            ->transitionTo(BookingStatus::Completed);

        $this->expectException(DomainException::class);
        $appointment->reschedule(new \BridgeWork\FlowCore\Booking\TimeRange(
            new DateTimeImmutable('2026-12-31T09:00:00+02:00'),
            new DateTimeImmutable('2026-12-31T09:30:00+02:00')
        ));
    }
    public function testReschedulePreservesServiceDuration(): void
    {
        $service = new ServiceDefinition('svc-1', 'Consultation', 1800, new Money(2500, 'EGP'));
        $request = BookingRequest::forService('customer-1', $service, 'staff-1', new DateTimeImmutable('2026-12-30T09:00:00+02:00'));
        $appointment = Appointment::fromRequest('appt-1', $request)->transitionTo(BookingStatus::Confirmed);
        $rescheduled = $appointment->reschedule(new \BridgeWork\FlowCore\Booking\TimeRange(
            new DateTimeImmutable('2026-12-31T10:00:00+02:00'),
            new DateTimeImmutable('2026-12-31T10:30:00+02:00')
        ));

        self::assertSame('10:00', $rescheduled->scheduledTime->start->format('H:i'));
        self::assertSame(BookingStatus::Confirmed, $rescheduled->status);
    }

    public function testRescheduleRejectsChangedDuration(): void
    {
        $service = new ServiceDefinition('svc-1', 'Consultation', 1800, new Money(2500, 'EGP'));
        $request = BookingRequest::forService('customer-1', $service, null, new DateTimeImmutable('2026-12-30T09:00:00+02:00'));
        $appointment = Appointment::fromRequest('appt-1', $request);

        $this->expectException(InvalidArgumentException::class);
        $appointment->reschedule(new \BridgeWork\FlowCore\Booking\TimeRange(
            new DateTimeImmutable('2026-12-31T10:00:00+02:00'),
            new DateTimeImmutable('2026-12-31T11:00:00+02:00')
        ));
    }

    public function testReschedulePreservesElapsedDurationAcrossDaylightSavingChange(): void
    {
        $zone = new DateTimeZone('America/New_York');
        $service = new ServiceDefinition('svc-1', 'Consultation', 3600, new Money(2500, 'USD'));
        $request = BookingRequest::forService(
            'customer-1',
            $service,
            null,
            new DateTimeImmutable('2026-03-08 01:30:00', $zone),
        );
        $appointment = Appointment::fromRequest('appt-1', $request);

        self::assertSame('03:30', $appointment->scheduledTime->end->format('H:i'));

        $rescheduled = $appointment->reschedule(new \BridgeWork\FlowCore\Booking\TimeRange(
            new DateTimeImmutable('2026-03-09 09:00:00', $zone),
            new DateTimeImmutable('2026-03-09 10:00:00', $zone),
        ));

        self::assertSame('10:00', $rescheduled->scheduledTime->end->format('H:i'));
    }

}
