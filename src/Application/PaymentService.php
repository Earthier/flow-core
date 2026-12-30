<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Application;

use BridgeWork\FlowCore\Audit\AuditEvent;
use BridgeWork\FlowCore\Authorization\AuthorizationException;
use BridgeWork\FlowCore\Authorization\CapabilityPolicy;
use BridgeWork\FlowCore\Cashier\CapturedPayment;
use BridgeWork\FlowCore\Cashier\CashMovementType;
use BridgeWork\FlowCore\Cashier\CashRegisterMovement;
use BridgeWork\FlowCore\Cashier\PaymentMethod;
use BridgeWork\FlowCore\Cashier\PaymentSettlement;
use BridgeWork\FlowCore\Cashier\Refund;
use BridgeWork\FlowCore\Ports\AuditWriter;
use BridgeWork\FlowCore\Ports\CashRegisterSessionRepository;
use BridgeWork\FlowCore\Ports\IdempotencyStore;
use BridgeWork\FlowCore\Ports\PaymentRepository;
use BridgeWork\FlowCore\Ports\RefundRepository;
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
 * Records confirmed payments and refunds against a finalized visit invoice.
 * Provider calls must be completed by the host before these commands are
 * invoked; no card data or provider secrets are handled here.
 */
final readonly class PaymentService
{
    public function __construct(
        private PaymentRepository $payments,
        private VisitInvoiceRepository $invoices,
        private RefundRepository $refunds,
        private VisitRepository $visits,
        private CashRegisterSessionRepository $registerSessions,
        private IdempotencyStore $idempotency,
        private AuditWriter $audit,
        private CapabilityPolicy $policy,
    ) {
    }

    public function assertCanCapture(string $tenantId, string $actorId, string $role): void
    {
        $this->authorize($tenantId, $actorId, $role, 'payment.capture');
    }

    public function assertCanRefund(string $tenantId, string $actorId, string $role): void
    {
        $this->authorize($tenantId, $actorId, $role, 'payment.refund');
    }

    public function capture(
        string $tenantId,
        string $actorId,
        string $role,
        string $paymentId,
        string $visitId,
        string $paymentReference,
        Money $amountDue,
        Money $amountPaid,
        PaymentMethod $method,
        DateTimeImmutable $capturedAt,
        IdempotencyKey $idempotencyKey,
        ?string $registerSessionId = null,
    ): CapturedPayment {
        $this->authorize($tenantId, $actorId, $role, 'payment.capture');
        if ($amountDue->isNegative() || $amountDue->isZero()) {
            throw new InvalidArgumentException('Invoice amount due must be positive.');
        }
        if ($amountDue->currency !== $amountPaid->currency) {
            throw new InvalidArgumentException('Payment and invoice currencies must match.');
        }
        $payload = [
            'action' => 'payment.capture',
            'payment_id' => $paymentId,
            'visit_id' => $visitId,
            'reference' => $paymentReference,
            'due_minor' => $amountDue->minor,
            'paid_minor' => $amountPaid->minor,
            'currency' => $amountDue->currency,
            'method' => $method->value,
            'captured_at' => $capturedAt->format('Y-m-d\TH:i:s.uP'),
            'actor_id' => $actorId,
            'register_session_id' => $registerSessionId,
        ];

        $result = $this->idempotency->execute(
            $tenantId,
            $idempotencyKey,
            self::requestHash($payload),
            function () use (
                $tenantId,
                $actorId,
                $paymentId,
                $visitId,
                $paymentReference,
                $amountDue,
                $amountPaid,
                $method,
                $capturedAt,
                $registerSessionId,
                $idempotencyKey
            ): array {
                $visit = $this->visits->findForTenant($tenantId, $visitId);
                if ($visit === null || !in_array($visit->status, [VisitStatus::ServiceCompleted, VisitStatus::AwaitingPayment, VisitStatus::Completed], true)) {
                    throw new DomainException('Payments can only be recorded for a visit awaiting settlement.');
                }

                $invoice = $this->invoices->findForVisit($tenantId, $visitId);
                if ($invoice === null) {
                    throw new DomainException('A finalized invoice must exist before payments can be recorded.');
                }
                if ($invoice->amountDue->minor !== $amountDue->minor
                    || $invoice->amountDue->currency !== $amountDue->currency) {
                    throw new DomainException('Payment amount due must match the finalized visit invoice.');
                }

                foreach ($this->payments->findForVisit($tenantId, $visitId) as $existingPayment) {
                    if ($existingPayment->amount->currency !== $amountDue->currency) {
                        throw new DomainException('All payments for one visit must use the invoice currency.');
                    }
                }
                $capturedSoFar = $this->payments->totalCapturedForVisit($tenantId, $visitId, $amountDue->currency);
                $remaining = $amountDue->subtract($capturedSoFar);
                if ($remaining->isNegative() || $remaining->isZero()) {
                    throw new DomainException('The invoice has already been fully paid.');
                }

                if ($method === PaymentMethod::Cash) {
                    if ($registerSessionId === null || trim($registerSessionId) === '') {
                        throw new DomainException('Cash payments require an open register session.');
                    }
                    $settlement = PaymentSettlement::cash($remaining->minor, $amountPaid->minor);
                } else {
                    if ($registerSessionId !== null) {
                        throw new DomainException('Non-cash payments must not change a cash register session.');
                    }
                    $settlement = PaymentSettlement::nonCash($remaining->minor, $amountPaid->minor, $method);
                }

                $payment = new CapturedPayment(
                    $paymentId,
                    $visitId,
                    $paymentReference,
                    new Money($settlement->amountAppliedMinor, $amountDue->currency),
                    $method,
                    $capturedAt,
                    $actorId,
                    $settlement->tenderedMinor,
                    $settlement->changeMinor
                );
                $saved = $this->payments->saveForTenant($tenantId, $payment);

                if ($method === PaymentMethod::Cash) {
                    $session = $this->registerSessions->findForTenant($tenantId, (string) $registerSessionId);
                    if ($session === null || !$session->isOpen()) {
                        throw new DomainException('The specified cash register session is not open for this tenant.');
                    }
                    $updatedSession = $session->record(new CashRegisterMovement(
                        CashMovementType::CashSale,
                        $saved->amount,
                        $paymentReference,
                        $capturedAt,
                        $actorId
                    ));
                    $this->registerSessions->saveForTenant($tenantId, $updatedSession);
                }

                $totalAfterCapture = $this->payments->totalCapturedForVisit($tenantId, $visitId, $amountDue->currency);
                if ($totalAfterCapture->minor >= $amountDue->minor
                    && $visit->status !== VisitStatus::Completed) {
                    $updatedVisit = $visit->transitionTo(VisitStatus::Completed, $capturedAt);
                    $this->visits->saveForTenant($tenantId, $updatedVisit);
                }

                $this->appendAudit($tenantId, $actorId, $idempotencyKey, 'payment.captured', $paymentId, $capturedAt, [
                    'visit_id' => $visitId,
                    'reference' => $paymentReference,
                    'amount_minor' => $saved->amount->minor,
                    'currency' => $saved->amount->currency,
                    'method' => $method->value,
                ]);

                return ['payment_id' => $saved->id];
            }
        );

        return $this->requirePayment($tenantId, $result);
    }

    public function refund(
        string $tenantId,
        string $actorId,
        string $role,
        string $refundId,
        string $paymentId,
        Money $amount,
        string $reason,
        DateTimeImmutable $refundedAt,
        IdempotencyKey $idempotencyKey,
        ?string $registerSessionId = null,
    ): Refund {
        $this->authorize($tenantId, $actorId, $role, 'payment.refund');
        $payload = [
            'action' => 'payment.refund',
            'refund_id' => $refundId,
            'payment_id' => $paymentId,
            'amount_minor' => $amount->minor,
            'currency' => $amount->currency,
            'reason' => $reason,
            'refunded_at' => $refundedAt->format('Y-m-d\TH:i:s.uP'),
            'actor_id' => $actorId,
            'register_session_id' => $registerSessionId,
        ];

        $result = $this->idempotency->execute(
            $tenantId,
            $idempotencyKey,
            self::requestHash($payload),
            function () use ($tenantId, $actorId, $refundId, $paymentId, $amount, $reason, $refundedAt, $registerSessionId, $idempotencyKey): array {
                $payment = $this->payments->findForTenant($tenantId, $paymentId);
                if ($payment === null) {
                    throw new DomainException('Original captured payment was not found for this tenant.');
                }
                $alreadyRefunded = $this->refunds->totalRefundedForPayment($tenantId, $paymentId, $payment->amount->currency);
                $refund = new Refund($refundId, $payment->reference, $amount, $refundedAt, $reason);
                $refund->assertWithinRemainingCapturedAmount($payment->amount, $alreadyRefunded);

                if ($payment->method === PaymentMethod::Cash) {
                    if ($registerSessionId === null || trim($registerSessionId) === '') {
                        throw new DomainException('Cash refunds require an open register session.');
                    }
                    $session = $this->registerSessions->findForTenant($tenantId, $registerSessionId);
                    if ($session === null || !$session->isOpen()) {
                        throw new DomainException('The specified cash register session is not open for this tenant.');
                    }
                    $updatedSession = $session->record(new CashRegisterMovement(
                        CashMovementType::CashRefund,
                        $amount,
                        'refund:' . $refundId,
                        $refundedAt,
                        $actorId
                    ));
                    $this->registerSessions->saveForTenant($tenantId, $updatedSession);
                } elseif ($registerSessionId !== null) {
                    throw new DomainException('Non-cash refunds must not change a cash register session.');
                }

                $saved = $this->refunds->saveForTenant($tenantId, $paymentId, $refund, $actorId);
                $this->appendAudit($tenantId, $actorId, $idempotencyKey, 'payment.refunded', $refundId, $refundedAt, [
                    'payment_id' => $paymentId,
                    'amount_minor' => $amount->minor,
                    'currency' => $amount->currency,
                ], 'refund');

                return ['refund_id' => $saved->id, 'payment_id' => $paymentId];
            }
        );

        return $this->requireRefund($tenantId, $result);
    }

    private function authorize(string $tenantId, string $actorId, string $role, string $capability): void
    {
        if (trim($tenantId) === '' || trim($actorId) === '' || trim($role) === '') {
            throw new InvalidArgumentException('Tenant, actor, and role must come from a trusted authenticated context.');
        }
        if (!$this->policy->allows($role, $capability)) {
            throw new AuthorizationException('Actor is not authorized to perform this payment operation.');
        }
    }

    /** @param array<string, scalar|null> $metadata */
    private function appendAudit(
        string $tenantId,
        string $actorId,
        IdempotencyKey $key,
        string $eventType,
        string $subjectId,
        DateTimeImmutable $occurredAt,
        array $metadata,
        string $subjectType = 'payment',
    ): void {
        $this->audit->append(new AuditEvent(
            hash('sha256', $tenantId . ':' . $key->value . ':' . $eventType),
            $tenantId,
            $actorId,
            $eventType,
            $subjectType,
            $subjectId,
            $occurredAt,
            $metadata
        ));
    }

    /** @param array<string, scalar|null> $payload */
    private static function requestHash(array $payload): string
    {
        try {
            return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
        } catch (JsonException $exception) {
            throw new RuntimeException('Payment command could not be normalized for idempotency.', 0, $exception);
        }
    }

    private function requirePayment(string $tenantId, mixed $result): CapturedPayment
    {
        if (!is_array($result) || !isset($result['payment_id']) || !is_string($result['payment_id'])) {
            throw new RuntimeException('Idempotency store returned an invalid payment command result.');
        }
        $payment = $this->payments->findForTenant($tenantId, $result['payment_id']);
        if ($payment === null) {
            throw new RuntimeException('Payment is missing after a successful capture command.');
        }

        return $payment;
    }

    private function requireRefund(string $tenantId, mixed $result): Refund
    {
        if (!is_array($result) || !isset($result['refund_id'], $result['payment_id'])
            || !is_string($result['refund_id']) || !is_string($result['payment_id'])) {
            throw new RuntimeException('Idempotency store returned an invalid refund command result.');
        }
        foreach ($this->refunds->findForPayment($tenantId, $result['payment_id']) as $refund) {
            if ($refund->id === $result['refund_id']) {
                return $refund;
            }
        }

        throw new RuntimeException('Refund is missing after a successful refund command.');
    }
}
