<?php

declare(strict_types=1);

namespace BridgeWork\\FlowCore\\Ports;

interface ResourceListRepository
{
    /**
     * @return array{items:list<array<string, mixed>>,total:int}
     */
    public function listBookings(string $tenantId, ?string $status, int $limit, int $offset): array;

    /**
     * @return array{items:list<array<string, mixed>>,total:int}
     */
    public function listVisits(string $tenantId, ?string $status, int $limit, int $offset): array;
}
