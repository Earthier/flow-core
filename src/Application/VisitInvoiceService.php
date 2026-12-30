<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Application;

use BridgeWork\FlowCore\Audit\AuditEvent;
use BridgeWork\FlowCore\Authorization\AuthorizationException;
use BridgeWork\FlowCore\Authorization\CapabilityPolicy;
use BridgeWork\FlowCore\Cashier\VisitInvoice;
use BridgeWork\FlowCore\Ports\AuditWriter;
use BridgeWork\FlowCore\Ports\IdempotencyStore;
use BridgeWork\FlowCore\Ports\VisitInvoiceRepository;
use BridgeWork\FlowCore\Ports\VisitRepository;
use BridgeWork\FlowCore\Shared\IdempotencyKey;
use BridgeWork\FlowCore\Shared\Money;
use BridgeWork\FlowCore\Visit\VisitStatus;
use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;
use JsonException;
use RuntimeException;

/**
 * Finalizes an invoice from a host-calculated authoritative total.
 *
 * Flow Core does not calculate taxes, discounts, products, or service totals.
 * The host must calculate the amount using trusted business data before calling.
 */
final readonly class VisitInvoiceService
{
    public function __construct(
        private VisitRepository $visits,
        private VisitInvoiceRepository $invoices,
        private IdempotencyStore $idempotency,
        private AuditWriter $audit,
        private CapabilityPolicy $policy,
    ) {
    }

    public function assertCanFinalize(string $tenantId, string $actorId, string $role): void
    {
        $this->authorize($tenantId, $actorId, $role);
    }

    public function finalize(
        string $tenantId,
        string $actorId,
        string $role,
        string $visitId,
        Money $amountDue,
        DateTimeImmutable $issuedAt,
        IdempotencyKey $idempotencyKey,
    ): VisitInvoice {
        $this->authorize($tenantId, $actorId, $role);
        $payload = [
            'action' => 'visit.invoice.finalize',
            'visit_id' => $visitId,
            'amount_minor' => $amountDue->minor,
            'currency' => $amountDue->currency,
            'issued_at' => $issuedAt->format('Y-m-d\TH:i:s.uP'),
            'actor_id' => $actorId,
        ];

        $result = $this->idempotency->execute(
            $tenantId,
            $idempotencyKey,
            self::requestHash($payload),
            function () use ($tenantId, $actorId, $visitId, $amountDue, $issuedAt, $idempotencyKey): array {
                $visit = $this->visits->findForTenant($tenantId, $visitId);
                if ($visit === null) {
                    throw new DomainException('Visit was not found for this tenant.');
                }
                if ($visit->status !== VisitStatus::AwaitingPayment) {
                    throw new DomainException('An invoice can only be finalized for a visit awaiting payment.');
                }
                if ($this->invoices->findForVisit($tenantId, $visitId) !== null) {
                    throw new DomainException('A finalized invoice already exists for this visit.');
                }

                $invoice = new VisitInvoice($visitId, $amountDue, $issuedAt);
                $saved = $this->invoices->saveForTenant($tenantId, $invoice);
                $this->audit->append(new AuditEvent(
                    hash('sha256', $tenantId . ':' . $idempotencyKey->value . ':visit.invoice.finalized'),
                    $tenantId,
                    $actorId,
                    'visit.invoice.finalized',
                    'visit_invoice',
                    $visitId,
                    $issuedAt,
                    ['amount_due_minor' => $amountDue->minor, 'currency' => $amountDue->currency]
                ));

                return ['visit_id' => $saved->visitId];
            }
        );

        if (!is_array($result) || ($result['visit_id'] ?? null) !== $visitId) {
            throw new RuntimeException('Idempotency store returned an invalid invoice result.');
        }
        $invoice = $this->invoices->findForVisit($tenantId, $visitId);
        if ($invoice === null) {
            throw new RuntimeException('Invoice is missing after successful finalization.');
        }

        return $invoice;
    }

    private function authorize(string $tenantId, string $actorId, string $role): void
    {
        if (trim($tenantId) === '' || trim($actorId) === '' || trim($role) === '') {
            throw new InvalidArgumentException('Tenant, actor, and role must come from trusted authenticated context.');
        }
        if (!$this->policy->allows($role, 'invoice.finalize')) {
            throw new AuthorizationException('Actor is not authorized to finalize invoices.');
        }
    }

    /** @param array<string, scalar> $payload */
    private static function requestHash(array $payload): string
    {
        try {
            return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
        } catch (JsonException $exception) {
            throw new RuntimeException('Invoice command could not be normalized for idempotency.', 0, $exception);
        }
    }
}
