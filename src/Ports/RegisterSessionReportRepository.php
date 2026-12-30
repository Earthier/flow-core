<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Ports;

interface RegisterSessionReportRepository
{
    /** @return array{total:int,items:list<array<string,mixed>>} */
    public function sessionSummary(string $tenantId, int $fromMicros, int $toMicros, int $limit, int $offset): array;
}
