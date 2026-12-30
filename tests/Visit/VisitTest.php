<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Tests\Visit;

use BridgeWork\FlowCore\Booking\Appointment;
use BridgeWork\FlowCore\Booking\BookingRequest;
use BridgeWork\FlowCore\Booking\BookingStatus;
use BridgeWork\FlowCore\Catalog\ServiceDefinition;
use BridgeWork\FlowCore\Shared\Money;
use BridgeWork\FlowCore\Visit\Visit;
use BridgeWork\FlowCore\Visit\VisitStatus;
use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class VisitTest extends TestCase
{
    public function testTracksVisitMilestones(): void
    {
        $service = new ServiceDefinition('svc-1', 'Consultation', 1800, new Money(2500, 'EGP'));
        $request = BookingRequest::forService('customer-1', $service, null, new DateTimeImmutable('2026-12-30T09:00:00+02:00'));
        $appointment = Appointment::fromRequest('appt-1', $request)->transitionTo(BookingStatus::Confirmed)->transitionTo(BookingStatus::CheckedIn);
        $visit = Visit::fromAppointment('visit-1', $appointment, new DateTimeImmutable('2026-12-30T09:05:00+02:00'));

        $visit = $visit->transitionTo(VisitStatus::InService, new DateTimeImmutable('2026-12-30T09:10:00+02:00'));
        $visit = $visit->transitionTo(VisitStatus::ServiceCompleted, new DateTimeImmutable('2026-12-30T09:40:00+02:00'));
        $visit = $visit->transitionTo(VisitStatus::AwaitingPayment, new DateTimeImmutable('2026-12-30T09:41:00+02:00'));
        $visit = $visit->transitionTo(VisitStatus::Completed, new DateTimeImmutable('2026-12-30T09:45:00+02:00'));

        self::assertSame(VisitStatus::Completed, $visit->status);
        self::assertSame('09:10', $visit->serviceStartedAt?->format('H:i'));
        self::assertSame('09:40', $visit->serviceCompletedAt?->format('H:i'));
        self::assertSame('09:45', $visit->completedAt?->format('H:i'));
    }

    public function testCannotCreateVisitBeforeAppointmentCheckIn(): void
    {
        $service = new ServiceDefinition('svc-1', 'Consultation', 1800, new Money(2500, 'EGP'));
        $request = BookingRequest::forService('customer-1', $service, null, new DateTimeImmutable());
        $appointment = Appointment::fromRequest('appt-1', $request);

        $this->expectException(DomainException::class);
        Visit::fromAppointment('visit-1', $appointment, new DateTimeImmutable());
    }

    public function testRejectsOutOfOrderVisitEvents(): void
    {
        $service = new ServiceDefinition('svc-1', 'Consultation', 1800, new Money(2500, 'EGP'));
        $request = BookingRequest::forService('customer-1', $service, null, new DateTimeImmutable('2026-12-30T09:00:00+02:00'));
        $appointment = Appointment::fromRequest('appt-1', $request)->transitionTo(BookingStatus::Confirmed)->transitionTo(BookingStatus::CheckedIn);
        $visit = Visit::fromAppointment('visit-1', $appointment, new DateTimeImmutable('2026-12-30T09:05:00+02:00'));

        $this->expectException(InvalidArgumentException::class);
        $visit->transitionTo(VisitStatus::InService, new DateTimeImmutable('2026-12-30T09:00:00+02:00'));
    }

    public function testCompletionCannotPrecedeAwaitingPaymentEvent(): void
    {
        $service = new ServiceDefinition('svc-1', 'Consultation', 1800, new Money(2500, 'EGP'));
        $request = BookingRequest::forService('customer-1', $service, null, new DateTimeImmutable('2026-12-30T09:00:00+02:00'));
        $appointment = Appointment::fromRequest('appt-1', $request)->transitionTo(BookingStatus::Confirmed)->transitionTo(BookingStatus::CheckedIn);
        $visit = Visit::fromAppointment('visit-1', $appointment, new DateTimeImmutable('2026-12-30T09:05:00+02:00'))
            ->transitionTo(VisitStatus::InService, new DateTimeImmutable('2026-12-30T09:10:00+02:00'))
            ->transitionTo(VisitStatus::ServiceCompleted, new DateTimeImmutable('2026-12-30T09:40:00+02:00'))
            ->transitionTo(VisitStatus::AwaitingPayment, new DateTimeImmutable('2026-12-30T09:45:00+02:00'));

        $this->expectException(InvalidArgumentException::class);
        $visit->transitionTo(VisitStatus::Completed, new DateTimeImmutable('2026-12-30T09:44:00+02:00'));
    }

}
