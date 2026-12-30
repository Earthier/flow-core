<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Application;

use BridgeWork\FlowCore\Authorization\AuthorizationException;
use BridgeWork\FlowCore\Authorization\CapabilityPolicy;
use BridgeWork\FlowCore\Ports\FinancialHistoryRepository;
use InvalidArgumentException;

/** Read-only, tenant-scoped access to invoices, payments, and refunds. */
final readonly class FinancialQueryService
{
    public function __construct(
        private FinancialHistoryRepository $history,
        private CapabilityPolicy $policy,
    ) {}

    /** @return array<string,mixed>|null */
    public function invoice(string $tenantId, string $actorId, string $role, string $visitId): ?array
    {
        $this->authorize($tenantId, $actorId, $role, 'invoice.read');
        return $this->history->findInvoice($tenantId, $visitId);
    }

    /** @return array{items:list<array<string,mixed>>,total:int} */
    public function payments(string $tenantId, string $actorId, string $role, string $visitId, int $limit, int $offset): array
    {
        $this->authorize($tenantId, $actorId, $role, 'payment.read');
        return $this->history->listPayments($tenantId, $visitId, $limit, $offset);
    }

    /** @return array{items:list<array<string,mixed>>,total:int} */
    public function refunds(string $tenantId, string $actorId, string $role, string $paymentId, int $limit, int $offset): array
    {
        $this->authorize($tenantId, $actorId, $role, 'payment.read');
        return $this->history->listRefunds($tenantId, $paymentId, $limit, $offset);
    }

    private function authorize(string $tenantId, string $actorId, string $role, string $capability): void
    {
        if (trim($tenantId) === '' || trim($actorId) === '' || trim($role) === '') {
            throw new InvalidArgumentException('Tenant, actor, and role must come from trusted authenticated context.');
        }
        if (!$this->policy->allows($role, $capability)) {
            throw new AuthorizationException('Actor is not authorized to read financial records.');
        }
    }
}
