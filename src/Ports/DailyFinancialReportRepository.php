<?php

declare(strict_types=1);

namespace BridgeWork\\FlowCore\\Ports;

interface DailyFinancialReportRepository
{
    /**
     * All timestamps are UTC Unix microseconds; the end is exclusive.
     *
     * @return array{
     *   payments:list<array{currency:string,method:string,total_minor:int,count:int}>,
     *   refunds:list<array{currency:string,total_minor:int,count:int}>
     * }
     */
    public function summarize(string $tenantId, int $startAt, int $endAt): array;
}
