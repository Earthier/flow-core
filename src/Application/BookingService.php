<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Application;

use BridgeWork\FlowCore\Audit\AuditEvent;
use BridgeWork\FlowCore\Authorization\AuthorizationException;
use BridgeWork\FlowCore\Authorization\CapabilityPolicy;
use BridgeWork\FlowCore\Booking\Appointment;
use BridgeWork\FlowCore\Booking\BookingRequest;
use BridgeWork\FlowCore\Booking\BookingStatus;
use BridgeWork\FlowCore\Booking\TimeRange;
use BridgeWork\FlowCore\Ports\AuditWriter;
use BridgeWork\FlowCore\Ports\BookingRepository;
use BridgeWork\FlowCore\Ports\BookingSchedulePolicy;
use BridgeWork\FlowCore\Ports\ServiceCatalogRepository;
use BridgeWork\FlowCore\Ports\IdempotencyStore;
use BridgeWork\FlowCore\Shared\IdempotencyKey;
use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;
use JsonException;
use RuntimeException;

/**
 * Application commands for creating and changing appointments.
 *
 * Tenant, actor, and role must be resolved by trusted host middleware. The
 * repository, idempotency store, and audit writer must participate in the same
 * database transaction for atomic booking and audit behavior.
 */
final readonly class BookingService
{
    public function __construct(
        private BookingRepository $bookings,
        private ServiceCatalogRepository $services,
        private BookingSchedulePolicy $schedulePolicy,
        private IdempotencyStore $idempotency,
        private AuditWriter $audit,
        private CapabilityPolicy $policy,
    ) {
    }

    public function assertCanCreate(string $tenantId, string $actorId, string $role): void
    {
        $this->authorize($tenantId, $actorId, $role, 'booking.create');
    }

    public function create(
        string $tenantId,
        string $actorId,
        string $role,
        string $appointmentId,
        BookingRequest $request,
        IdempotencyKey $idempotencyKey,
    ): Appointment {
        $this->authorize($tenantId, $actorId, $role, 'booking.create');
        $payload = [
            'action' => 'booking.create',
            'appointment_id' => $appointmentId,
            'service_id' => $request->serviceId,
            'customer_id' => $request->customerId,
            'staff_id' => $request->staffId,
            'starts_at' => $request->requestedTime->start->format('Y-m-d\TH:i:s.uP'),
            'ends_at' => $request->requestedTime->end->format('Y-m-d\TH:i:s.uP'),
            'price_minor' => $request->quotedPrice->minor,
            'currency' => $request->quotedPrice->currency,
            'actor_id' => $actorId,
        ];

        $result = $this->idempotency->execute(
            $tenantId,
            $idempotencyKey,
            self::requestHash($payload),
            function () use ($tenantId, $actorId, $appointmentId, $request, $idempotencyKey): array {
                $this->assertCurrentService($tenantId, $request);
                $this->schedulePolicy->assertBookable($tenantId, $request->staffId, $request->requestedTime);
                if ($request->staffId !== null && $this->bookings->findConflictsForStaff(
                    $tenantId,
                    $request->staffId,
                    $request->requestedTime
                ) !== []) {
                    throw new DomainException('Requested staff member is not available for this time.');
                }

                $appointment = Appointment::fromRequest($appointmentId, $request);
                $saved = $this->bookings->saveForTenant($tenantId, $appointment);
                $this->appendAudit($tenantId, $actorId, $idempotencyKey, 'booking.created', $appointmentId, new DateTimeImmutable('now'), [
                    'service_id' => $request->serviceId,
                    'staff_assigned' => $request->staffId !== null,
                    'starts_at' => $request->requestedTime->start->format('Y-m-d\TH:i:s.uP'),
                    'ends_at' => $request->requestedTime->end->format('Y-m-d\TH:i:s.uP'),
                    'price_minor' => $request->quotedPrice->minor,
                    'currency' => $request->quotedPrice->currency,
                ]);

                return ['appointment_id' => $saved->id];
            }
        );

        return $this->requireAppointment($tenantId, $result);
    }

    public function transition(
        string $tenantId,
        string $actorId,
        string $role,
        string $appointmentId,
        BookingStatus $nextStatus,
        IdempotencyKey $idempotencyKey,
    ): Appointment {
        $this->authorize($tenantId, $actorId, $role, 'booking.transition');
        $payload = [
            'action' => 'booking.transition',
            'appointment_id' => $appointmentId,
            'next_status' => $nextStatus->value,
            'actor_id' => $actorId,
        ];

        $result = $this->idempotency->execute(
            $tenantId,
            $idempotencyKey,
            self::requestHash($payload),
            function () use ($tenantId, $actorId, $appointmentId, $nextStatus, $idempotencyKey): array {
                $appointment = $this->bookings->findForTenant($tenantId, $appointmentId);
                if ($appointment === null) {
                    throw new DomainException('Appointment was not found for this tenant.');
                }

                $updated = $appointment->transitionTo($nextStatus);
                $saved = $this->bookings->saveForTenant($tenantId, $updated);
                $this->appendAudit($tenantId, $actorId, $idempotencyKey, 'booking.status_changed', $appointmentId, new DateTimeImmutable('now'), [
                    'from_status' => $appointment->status->value,
                    'to_status' => $nextStatus->value,
                ]);

                return ['appointment_id' => $saved->id];
            }
        );

        return $this->requireAppointment($tenantId, $result);
    }

    public function reschedule(
        string $tenantId,
        string $actorId,
        string $role,
        string $appointmentId,
        TimeRange $newTime,
        IdempotencyKey $idempotencyKey,
    ): Appointment {
        $this->authorize($tenantId, $actorId, $role, 'booking.reschedule');
        $payload = [
            'action' => 'booking.reschedule',
            'appointment_id' => $appointmentId,
            'starts_at' => $newTime->start->format('Y-m-d\TH:i:s.uP'),
            'ends_at' => $newTime->end->format('Y-m-d\TH:i:s.uP'),
            'actor_id' => $actorId,
        ];

        $result = $this->idempotency->execute(
            $tenantId,
            $idempotencyKey,
            self::requestHash($payload),
            function () use ($tenantId, $actorId, $appointmentId, $newTime, $idempotencyKey): array {
                $appointment = $this->bookings->findForTenant($tenantId, $appointmentId);
                if ($appointment === null) {
                    throw new DomainException('Appointment was not found for this tenant.');
                }

                $this->schedulePolicy->assertBookable($tenantId, $appointment->staffId, $newTime);
                if ($appointment->staffId !== null && $this->bookings->findConflictsForStaff(
                    $tenantId,
                    $appointment->staffId,
                    $newTime,
                    $appointmentId
                ) !== []) {
                    throw new DomainException('Requested staff member is not available for the new time.');
                }

                $updated = $appointment->reschedule($newTime);
                $saved = $this->bookings->saveForTenant($tenantId, $updated);
                $this->appendAudit($tenantId, $actorId, $idempotencyKey, 'booking.rescheduled', $appointmentId, new DateTimeImmutable('now'), [
                    'starts_at' => $newTime->start->format('Y-m-d\TH:i:s.uP'),
                    'ends_at' => $newTime->end->format('Y-m-d\TH:i:s.uP'),
                ]);

                return ['appointment_id' => $saved->id];
            }
        );

        return $this->requireAppointment($tenantId, $result);
    }

    private function assertCurrentService(string $tenantId, BookingRequest $request): void
    {
        $service = $this->services->findForTenant($tenantId, $request->serviceId);
        if ($service === null) {
            throw new DomainException('Service was not found for this tenant.');
        }
        if (!$service->active) {
            throw new DomainException('Inactive services cannot receive new bookings.');
        }
        if ($request->quotedPrice->currency !== $service->basePrice->currency) {
            throw new DomainException('Booking quote currency no longer matches the current service currency.');
        }

        try {
            $expectedEnd = $request->requestedTime->start->modify(
                sprintf('+%d seconds', $service->durationSeconds)
            );
        } catch (\Throwable $error) {
            throw new DomainException('Current service duration is outside the supported date range.', 0, $error);
        }
        if ($expectedEnd === false || $expectedEnd != $request->requestedTime->end) {
            throw new DomainException('Booking duration no longer matches the current service definition.');
        }
    }

    private function authorize(string $tenantId, string $actorId, string $role, string $capability): void
    {
        if (trim($tenantId) === '' || trim($actorId) === '' || trim($role) === '') {
            throw new InvalidArgumentException('Tenant, actor, and role must come from a trusted authenticated context.');
        }
        if (!$this->policy->allows($role, $capability)) {
            throw new AuthorizationException('Actor is not authorized to perform this booking operation.');
        }
    }

    /** @param array<string, scalar> $metadata */
    private function appendAudit(
        string $tenantId,
        string $actorId,
        IdempotencyKey $key,
        string $eventType,
        string $appointmentId,
        DateTimeImmutable $occurredAt,
        array $metadata,
    ): void {
        $this->audit->append(new AuditEvent(
            hash('sha256', $tenantId . ':' . $key->value . ':' . $eventType),
            $tenantId,
            $actorId,
            $eventType,
            'appointment',
            $appointmentId,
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
            throw new RuntimeException('Booking command could not be normalized for idempotency.', 0, $exception);
        }
    }

    private function requireAppointment(string $tenantId, mixed $result): Appointment
    {
        if (!is_array($result) || !isset($result['appointment_id']) || !is_string($result['appointment_id'])) {
            throw new RuntimeException('Idempotency store returned an invalid booking command result.');
        }

        $appointment = $this->bookings->findForTenant($tenantId, $result['appointment_id']);
        if ($appointment === null) {
            throw new RuntimeException('Appointment is missing after a successful booking command.');
        }

        return $appointment;
    }
}
