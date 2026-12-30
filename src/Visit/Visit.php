<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Visit;

use BridgeWork\FlowCore\Booking\Appointment;
use BridgeWork\FlowCore\Booking\BookingStatus;
use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;

final readonly class Visit
{
    private function __construct(
        public string $id,
        public string $appointmentId,
        public string $customerId,
        public VisitStatus $status,
        public DateTimeImmutable $checkedInAt,
        public ?DateTimeImmutable $serviceStartedAt,
        public ?DateTimeImmutable $serviceCompletedAt,
        public ?DateTimeImmutable $awaitingPaymentAt,
        public ?DateTimeImmutable $completedAt,
        public ?DateTimeImmutable $voidedAt,
    ) {
    }

    public static function fromAppointment(
        string $visitId,
        Appointment $appointment,
        DateTimeImmutable $checkedInAt,
    ): self {
        if (trim($visitId) === '') {
            throw new InvalidArgumentException('Visit ID is required.');
        }
        if ($appointment->status !== BookingStatus::CheckedIn) {
            throw new DomainException('A visit can only be created from a checked-in appointment.');
        }

        return new self(
            $visitId,
            $appointment->id,
            $appointment->customerId,
            VisitStatus::CheckedIn,
            $checkedInAt,
            null,
            null,
            null,
            null,
            null,
        );
    }

    public function transitionTo(VisitStatus $next, DateTimeImmutable $occurredAt): self
    {
        (new VisitLifecycle())->transition($this->status, $next);

        $latestEvent = $this->voidedAt
            ?? $this->completedAt
            ?? $this->awaitingPaymentAt
            ?? $this->serviceCompletedAt
            ?? $this->serviceStartedAt
            ?? $this->checkedInAt;

        if ($occurredAt < $latestEvent) {
            throw new InvalidArgumentException('Visit events must be recorded in chronological order.');
        }

        return new self(
            $this->id,
            $this->appointmentId,
            $this->customerId,
            $next,
            $this->checkedInAt,
            $next === VisitStatus::InService ? $occurredAt : $this->serviceStartedAt,
            $next === VisitStatus::ServiceCompleted ? $occurredAt : $this->serviceCompletedAt,
            $next === VisitStatus::AwaitingPayment ? $occurredAt : $this->awaitingPaymentAt,
            $next === VisitStatus::Completed ? $occurredAt : $this->completedAt,
            $next === VisitStatus::Voided ? $occurredAt : $this->voidedAt,
        );
    }
}
