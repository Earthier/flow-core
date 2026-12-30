<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Application;

use BridgeWork\FlowCore\Audit\AuditEvent;
use BridgeWork\FlowCore\Booking\BookingStatus;
use BridgeWork\FlowCore\Authorization\AuthorizationException;
use BridgeWork\FlowCore\Authorization\CapabilityPolicy;
use BridgeWork\FlowCore\Ports\AuditWriter;
use BridgeWork\FlowCore\Ports\BookingRepository;
use BridgeWork\FlowCore\Ports\IdempotencyStore;
use BridgeWork\FlowCore\Ports\VisitRepository;
use BridgeWork\FlowCore\Shared\IdempotencyKey;
use BridgeWork\FlowCore\Visit\Visit;
use BridgeWork\FlowCore\Visit\VisitStatus;
use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;
use JsonException;
use RuntimeException;

/**
 * Application commands for front-desk visit operations.
 *
 * The host must supply trusted tenant/actor/role context and configure all
 * storage adapters to participate in one transaction boundary.
 */
final readonly class VisitService
{
    public function __construct(
        private BookingRepository $bookings,
        private VisitRepository $visits,
        private IdempotencyStore $idempotency,
        private AuditWriter $audit,
        private CapabilityPolicy $policy,
    ) {
    }

    public function openFromCheckedInAppointment(
        string $tenantId,
        string $actorId,
        string $role,
        string $visitId,
        string $appointmentId,
        DateTimeImmutable $checkedInAt,
        IdempotencyKey $idempotencyKey,
    ): Visit {
        $this->authorize($tenantId, $actorId, $role, 'visit.open');
        $payload = [
            'action' => 'visit.open',
            'visit_id' => $visitId,
            'appointment_id' => $appointmentId,
            'checked_in_at' => $checkedInAt->format('Y-m-d\TH:i:s.uP'),
            'actor_id' => $actorId,
        ];

        $result = $this->idempotency->execute(
            $tenantId,
            $idempotencyKey,
            self::requestHash($payload),
            function () use ($tenantId, $actorId, $visitId, $appointmentId, $checkedInAt, $idempotencyKey): array {
                $appointment = $this->bookings->findForTenant($tenantId, $appointmentId);
                if ($appointment === null) {
                    throw new DomainException('Appointment was not found for this tenant.');
                }
                if ($this->visits->findForAppointment($tenantId, $appointmentId) !== null) {
                    throw new DomainException('A visit already exists for this appointment.');
                }

                $visit = Visit::fromAppointment($visitId, $appointment, $checkedInAt);
                $saved = $this->visits->saveForTenant($tenantId, $visit);
                $this->appendAudit($tenantId, $actorId, $idempotencyKey, 'visit.opened', $visitId, $checkedInAt, [
                    'appointment_id' => $appointmentId,
                ]);

                return ['visit_id' => $saved->id];
            }
        );

        return $this->requireVisit($tenantId, $result);
    }

    public function transition(
        string $tenantId,
        string $actorId,
        string $role,
        string $visitId,
        VisitStatus $nextStatus,
        DateTimeImmutable $occurredAt,
        IdempotencyKey $idempotencyKey,
    ): Visit {
        $this->authorize($tenantId, $actorId, $role, 'visit.transition');
        $payload = [
            'action' => 'visit.transition',
            'visit_id' => $visitId,
            'next_status' => $nextStatus->value,
            'occurred_at' => $occurredAt->format('Y-m-d\TH:i:s.uP'),
            'actor_id' => $actorId,
        ];

        $result = $this->idempotency->execute(
            $tenantId,
            $idempotencyKey,
            self::requestHash($payload),
            function () use ($tenantId, $actorId, $visitId, $nextStatus, $occurredAt, $idempotencyKey): array {
                $visit = $this->visits->findForTenant($tenantId, $visitId);
                if ($visit === null) {
                    throw new DomainException('Visit was not found for this tenant.');
                }

                $updated = $visit->transitionTo($nextStatus, $occurredAt);
                $this->synchronizeAppointmentStatus($tenantId, $visit->appointmentId, $nextStatus);
                $saved = $this->visits->saveForTenant($tenantId, $updated);
                $this->appendAudit($tenantId, $actorId, $idempotencyKey, 'visit.status_changed', $visitId, $occurredAt, [
                    'from_status' => $visit->status->value,
                    'to_status' => $nextStatus->value,
                ]);

                return ['visit_id' => $saved->id];
            }
        );

        return $this->requireVisit($tenantId, $result);
    }

    private function synchronizeAppointmentStatus(
        string $tenantId,
        string $appointmentId,
        VisitStatus $nextStatus,
    ): void {
        $bookingStatus = match ($nextStatus) {
            VisitStatus::InService => BookingStatus::InService,
            VisitStatus::ServiceCompleted => BookingStatus::Completed,
            default => null,
        };
        if ($bookingStatus === null) {
            return;
        }

        $appointment = $this->bookings->findForTenant($tenantId, $appointmentId);
        if ($appointment === null) {
            throw new DomainException('Appointment linked to the visit was not found for this tenant.');
        }
        if ($appointment->status === $bookingStatus) {
            return;
        }

        $this->bookings->saveForTenant($tenantId, $appointment->transitionTo($bookingStatus));
    }

    private function authorize(string $tenantId, string $actorId, string $role, string $capability): void
    {
        if (trim($tenantId) === '' || trim($actorId) === '' || trim($role) === '') {
            throw new InvalidArgumentException('Tenant, actor, and role must come from a trusted authenticated context.');
        }
        if (!$this->policy->allows($role, $capability)) {
            throw new AuthorizationException('Actor is not authorized to perform this visit operation.');
        }
    }

    /** @param array<string, scalar> $metadata */
    private function appendAudit(
        string $tenantId,
        string $actorId,
        IdempotencyKey $key,
        string $eventType,
        string $visitId,
        DateTimeImmutable $occurredAt,
        array $metadata,
    ): void {
        $this->audit->append(new AuditEvent(
            hash('sha256', $tenantId . ':' . $key->value . ':' . $eventType),
            $tenantId,
            $actorId,
            $eventType,
            'visit',
            $visitId,
            $occurredAt,
            $metadata
        ));
    }

    /** @param array<string, scalar> $payload */
    private static function requestHash(array $payload): string
    {
        try {
            return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
        } catch (JsonException $exception) {
            throw new RuntimeException('Visit command could not be normalized for idempotency.', 0, $exception);
        }
    }

    private function requireVisit(string $tenantId, mixed $result): Visit
    {
        if (!is_array($result) || !isset($result['visit_id']) || !is_string($result['visit_id'])) {
            throw new RuntimeException('Idempotency store returned an invalid visit command result.');
        }

        $visit = $this->visits->findForTenant($tenantId, $result['visit_id']);
        if ($visit === null) {
            throw new RuntimeException('Visit is missing after a successful visit command.');
        }

        return $visit;
    }
}
