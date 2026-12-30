<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Ports;

interface FinancialHistoryRepository
{
    /** @return array<string,mixed>|null */
    public function findInvoice(string $tenantId, string $visitId): ?array;

    /** @return array{items:list<array<string,mixed>>,total:int} */
    public function listPayments(string $tenantId, string $visitId, int $limit, int $offset): array;

    /** @return array{items:list<array<string,mixed>>,total:int} */
    public function listRefunds(string $tenantId, string $paymentId, int $limit, int $offset): array;
}
