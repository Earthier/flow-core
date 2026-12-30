<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Application;

use BridgeWork\FlowCore\Authorization\AuthorizationException;
use BridgeWork\FlowCore\Authorization\CapabilityPolicy;
use BridgeWork\FlowCore\Booking\Appointment;
use BridgeWork\FlowCore\Ports\BookingRepository;
use BridgeWork\FlowCore\Ports\VisitRepository;
use BridgeWork\FlowCore\Visit\Visit;
use InvalidArgumentException;

/** Tenant-scoped, read-only access to individual bookings and visits. */
final readonly class ResourceQueryService
{
    public function __construct(
        private BookingRepository $bookings,
        private VisitRepository $visits,
        private CapabilityPolicy $policy,
    ) {
    }

    public function findBooking(string $tenantId, string $actorId, string $role, string $appointmentId): ?Appointment
    {
        $this->authorize($tenantId, $actorId, $role, 'booking.read');

        return $this->bookings->findForTenant($tenantId, $appointmentId);
    }

    public function findVisit(string $tenantId, string $actorId, string $role, string $visitId): ?Visit
    {
        $this->authorize($tenantId, $actorId, $role, 'visit.read');

        return $this->visits->findForTenant($tenantId, $visitId);
    }

    private function authorize(string $tenantId, string $actorId, string $role, string $capability): void
    {
        if (trim($tenantId) === '' || trim($actorId) === '' || trim($role) === '') {
            throw new InvalidArgumentException('Tenant, actor, and role must come from trusted authenticated context.');
        }
        if (!$this->policy->allows($role, $capability)) {
            throw new AuthorizationException('Actor is not authorized to read this resource.');
        }
    }
}
