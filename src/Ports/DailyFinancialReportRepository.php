<?php

declare(strict_types=1);

namespace BridgeWork\\FlowCore\\Ports;

interface DailyFinancialReportRepository
{
    /** @return list<array{date:string,currency:string,captured_minor:int,refunded_minor:int,payment_count:int,refund_count:int,payment_methods:array<string,int>}> */
    public function dailySummary(string $tenantId, int $fromMicros, int $toMicros): array;
}
