<?php

declare(strict_types=1);

namespace BridgeWork\\FlowCore\\Application;

use BridgeWork\\FlowCore\\Authorization\\AuthorizationException;
use BridgeWork\\FlowCore\\Authorization\\CapabilityPolicy;
use BridgeWork\\FlowCore\\Ports\\ResourceListRepository;
use InvalidArgumentException;

final readonly class ResourceListService
{
    public function __construct(
        private ResourceListRepository $resources,
        private CapabilityPolicy $policy,
    ) {
    }

    /** @return array{items:list<array<string, mixed>>,total:int} */
    public function bookings(string $tenantId, string $actorId, string $role, ?string $status, int $limit, int $offset): array
    {
        $this->authorize($tenantId, $actorId, $role, 'booking.read');
        return $this->resources->listBookings($tenantId, $status, $limit, $offset);
    }

    /** @return array{items:list<array<string, mixed>>,total:int} */
    public function visits(string $tenantId, string $actorId, string $role, ?string $status, int $limit, int $offset): array
    {
        $this->authorize($tenantId, $actorId, $role, 'visit.read');
        return $this->resources->listVisits($tenantId, $status, $limit, $offset);
    }

    private function authorize(string $tenantId, string $actorId, string $role, string $capability): void
    {
        if (trim($tenantId) === '' || trim($actorId) === '' || trim($role) === '') {
            throw new InvalidArgumentException('Tenant, actor, and role must come from trusted authenticated context.');
        }
        if (!$this->policy->allows($role, $capability)) {
            throw new AuthorizationException('Actor is not authorized to list this resource.');
        }
    }
}
