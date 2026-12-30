<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Application;

use BridgeWork\FlowCore\Audit\AuditEvent;
use BridgeWork\FlowCore\Authorization\AuthorizationException;
use BridgeWork\FlowCore\Authorization\CapabilityPolicy;
use BridgeWork\FlowCore\Cashier\CashMovementType;
use BridgeWork\FlowCore\Cashier\CashRegisterMovement;
use BridgeWork\FlowCore\Cashier\CashRegisterSession;
use BridgeWork\FlowCore\Ports\AuditWriter;
use BridgeWork\FlowCore\Ports\CashRegisterSessionRepository;
use BridgeWork\FlowCore\Ports\IdempotencyStore;
use BridgeWork\FlowCore\Shared\IdempotencyKey;
use BridgeWork\FlowCore\Shared\Money;
use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;
use JsonException;
use RuntimeException;

/**
 * Application commands for register sessions.
 *
 * Tenant, actor, and role values must come from trusted host-side authentication
 * and tenant resolution. All adapters must share a transaction boundary for
 * the idempotency record, register writes, and audit event.
 */
final readonly class RegisterSessionService
{
    public function __construct(
        private CashRegisterSessionRepository $sessions,
        private IdempotencyStore $idempotency,
        private AuditWriter $audit,
        private CapabilityPolicy $policy,
    ) {
    }

    public function open(
        string $tenantId,
        string $actorId,
        string $role,
        string $sessionId,
        string $registerId,
        Money $openingFloat,
        DateTimeImmutable $openedAt,
        IdempotencyKey $idempotencyKey,
    ): CashRegisterSession {
        $this->authorize($tenantId, $actorId, $role, 'register.open');
        $payload = [
            'action' => 'register.open',
            'session_id' => $sessionId,
            'register_id' => $registerId,
            'opening_minor' => $openingFloat->minor,
            'currency' => $openingFloat->currency,
            'opened_at' => $openedAt->format('Y-m-d\TH:i:s.uP'),
            'actor_id' => $actorId,
        ];

        $result = $this->idempotency->execute(
            $tenantId,
            $idempotencyKey,
            self::requestHash($payload),
            function () use ($tenantId, $actorId, $sessionId, $registerId, $openingFloat, $openedAt, $idempotencyKey): array {
                if ($this->sessions->findOpenForRegister($tenantId, $registerId) !== null) {
                    throw new DomainException('This register already has an open session.');
                }

                $session = CashRegisterSession::open($sessionId, $registerId, $actorId, $openedAt, $openingFloat);
                $saved = $this->sessions->saveForTenant($tenantId, $session);
                $this->appendAudit($tenantId, $actorId, $idempotencyKey, 'register.opened', $sessionId, $openedAt, [
                    'register_id' => $registerId,
                    'currency' => $openingFloat->currency,
                    'opening_float_minor' => $openingFloat->minor,
                ]);

                return ['session_id' => $saved->id];
            }
        );

        return $this->requireSession($tenantId, $result);
    }

    public function recordMovement(
        string $tenantId,
        string $actorId,
        string $role,
        string $sessionId,
        CashMovementType $type,
        Money $amount,
        string $reference,
        DateTimeImmutable $occurredAt,
        IdempotencyKey $idempotencyKey,
    ): CashRegisterSession {
        $this->authorize($tenantId, $actorId, $role, 'register.movement.record');
        $payload = [
            'action' => 'register.movement.record',
            'session_id' => $sessionId,
            'movement_type' => $type->value,
            'amount_minor' => $amount->minor,
            'currency' => $amount->currency,
            'reference' => $reference,
            'occurred_at' => $occurredAt->format('Y-m-d\TH:i:s.uP'),
            'actor_id' => $actorId,
        ];

        $result = $this->idempotency->execute(
            $tenantId,
            $idempotencyKey,
            self::requestHash($payload),
            function () use ($tenantId, $actorId, $sessionId, $type, $amount, $reference, $occurredAt, $idempotencyKey): array {
                $session = $this->sessions->findForTenant($tenantId, $sessionId);
                if ($session === null) {
                    throw new DomainException('Register session was not found for this tenant.');
                }

                $updated = $session->record(new CashRegisterMovement($type, $amount, $reference, $occurredAt, $actorId));
                $saved = $this->sessions->saveForTenant($tenantId, $updated);
                $this->appendAudit($tenantId, $actorId, $idempotencyKey, 'register.movement.recorded', $sessionId, $occurredAt, [
                    'movement_type' => $type->value,
                    'reference' => $reference,
                    'amount_minor' => $amount->minor,
                    'currency' => $amount->currency,
                ]);

                return ['session_id' => $saved->id];
            }
        );

        return $this->requireSession($tenantId, $result);
    }

    public function close(
        string $tenantId,
        string $actorId,
        string $role,
        string $sessionId,
        Money $countedBalance,
        DateTimeImmutable $closedAt,
        IdempotencyKey $idempotencyKey,
    ): CashRegisterSession {
        $this->authorize($tenantId, $actorId, $role, 'register.close');
        $payload = [
            'action' => 'register.close',
            'session_id' => $sessionId,
            'counted_minor' => $countedBalance->minor,
            'currency' => $countedBalance->currency,
            'closed_at' => $closedAt->format('Y-m-d\TH:i:s.uP'),
            'actor_id' => $actorId,
        ];

        $result = $this->idempotency->execute(
            $tenantId,
            $idempotencyKey,
            self::requestHash($payload),
            function () use ($tenantId, $actorId, $sessionId, $countedBalance, $closedAt, $idempotencyKey): array {
                $session = $this->sessions->findForTenant($tenantId, $sessionId);
                if ($session === null) {
                    throw new DomainException('Register session was not found for this tenant.');
                }

                $closed = $session->close($countedBalance, $closedAt, $actorId);
                $saved = $this->sessions->saveForTenant($tenantId, $closed);
                $this->appendAudit($tenantId, $actorId, $idempotencyKey, 'register.closed', $sessionId, $closedAt, [
                    'expected_minor' => $closed->closeout?->expectedBalance->minor ?? 0,
                    'counted_minor' => $countedBalance->minor,
                    'variance_minor' => $closed->closeout?->variance->minor ?? 0,
                    'currency' => $countedBalance->currency,
                ]);

                return ['session_id' => $saved->id];
            }
        );

        return $this->requireSession($tenantId, $result);
    }

    private function authorize(string $tenantId, string $actorId, string $role, string $capability): void
    {
        if (trim($tenantId) === '' || trim($actorId) === '' || trim($role) === '') {
            throw new InvalidArgumentException('Tenant, actor, and role must come from a trusted authenticated context.');
        }
        if (!$this->policy->allows($role, $capability)) {
            throw new AuthorizationException('Actor is not authorized to perform this register operation.');
        }
    }

    /** @param array<string, scalar> $metadata */
    private function appendAudit(
        string $tenantId,
        string $actorId,
        IdempotencyKey $key,
        string $eventType,
        string $sessionId,
        DateTimeImmutable $occurredAt,
        array $metadata,
    ): void {
        $eventId = hash('sha256', $tenantId . ':' . $key->value . ':' . $eventType);
        $this->audit->append(new AuditEvent(
            $eventId,
            $tenantId,
            $actorId,
            $eventType,
            'register_session',
            $sessionId,
            $occurredAt,
            $metadata
        ));
    }

    /** @param array<string, scalar> $payload */
    private static function requestHash(array $payload): string
    {
        try {
            return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
        } catch (JsonException $exception) {
            throw new RuntimeException('Register command could not be normalized for idempotency.', 0, $exception);
        }
    }

    /** @param mixed $result */
    private function requireSession(string $tenantId, mixed $result): CashRegisterSession
    {
        if (!is_array($result) || !isset($result['session_id']) || !is_string($result['session_id'])) {
            throw new RuntimeException('Idempotency store returned an invalid register command result.');
        }

        $session = $this->sessions->findForTenant($tenantId, $result['session_id']);
        if ($session === null) {
            throw new RuntimeException('Register session is missing after a successful command.');
        }

        return $session;
    }
}
