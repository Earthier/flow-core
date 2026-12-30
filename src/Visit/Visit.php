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
        public int $version,
    ) {
        if ($version < 1) {
            throw new InvalidArgumentException('Visit version must be positive.');
        }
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
            1,
        );
    }

    public static function reconstitute(
        string $id,
        string $appointmentId,
        string $customerId,
        VisitStatus $status,
        DateTimeImmutable $checkedInAt,
        ?DateTimeImmutable $serviceStartedAt,
        ?DateTimeImmutable $serviceCompletedAt,
        ?DateTimeImmutable $awaitingPaymentAt,
        ?DateTimeImmutable $completedAt,
        ?DateTimeImmutable $voidedAt,
        int $version,
    ): self {
        foreach ([$id, $appointmentId, $customerId] as $identifier) {
            if (trim($identifier) === '') {
                throw new InvalidArgumentException('Persisted visit identifiers cannot be blank.');
            }
        }

        $timeline = array_values(array_filter([
            $checkedInAt,
            $serviceStartedAt,
            $serviceCompletedAt,
            $awaitingPaymentAt,
            $completedAt,
            $voidedAt,
        ], static fn (?DateTimeImmutable $date): bool => $date !== null));

        for ($index = 1, $count = count($timeline); $index < $count; ++$index) {
            if ($timeline[$index] < $timeline[$index - 1]) {
                throw new InvalidArgumentException('Persisted visit timestamps must be chronological.');
            }
        }

        $validState = match ($status) {
            VisitStatus::CheckedIn => $serviceStartedAt === null
                && $serviceCompletedAt === null && $awaitingPaymentAt === null
                && $completedAt === null && $voidedAt === null,
            VisitStatus::InService => $serviceStartedAt !== null
                && $serviceCompletedAt === null && $awaitingPaymentAt === null
                && $completedAt === null && $voidedAt === null,
            VisitStatus::ServiceCompleted => $serviceStartedAt !== null
                && $serviceCompletedAt !== null && $awaitingPaymentAt === null
                && $completedAt === null && $voidedAt === null,
            VisitStatus::AwaitingPayment => $serviceStartedAt !== null
                && $serviceCompletedAt !== null && $awaitingPaymentAt !== null
                && $completedAt === null && $voidedAt === null,
            VisitStatus::Completed => $serviceStartedAt !== null
                && $serviceCompletedAt !== null && $completedAt !== null && $voidedAt === null,
            VisitStatus::Voided => $voidedAt !== null && $completedAt === null,
        };
        if (!$validState) {
            throw new InvalidArgumentException('Persisted visit status does not match its milestone timestamps.');
        }

        return new self(
            $id,
            $appointmentId,
            $customerId,
            $status,
            $checkedInAt,
            $serviceStartedAt,
            $serviceCompletedAt,
            $awaitingPaymentAt,
            $completedAt,
            $voidedAt,
            $version
        );
    }

    public function withVersion(int $version): self
    {
        return self::reconstitute(
            $this->id,
            $this->appointmentId,
            $this->customerId,
            $this->status,
            $this->checkedInAt,
            $this->serviceStartedAt,
            $this->serviceCompletedAt,
            $this->awaitingPaymentAt,
            $this->completedAt,
            $this->voidedAt,
            $version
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
            $this->version,
        );
    }
}
