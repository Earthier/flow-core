<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Http;

use BridgeWork\FlowCore\Application\RegisterSessionService;
use BridgeWork\FlowCore\Authorization\AuthorizationException;
use BridgeWork\FlowCore\Cashier\CashMovementType;
use BridgeWork\FlowCore\Cashier\CashRegisterMovement;
use BridgeWork\FlowCore\Cashier\CashRegisterSession;
use BridgeWork\FlowCore\Identity\TenantContext;
use BridgeWork\FlowCore\Shared\IdempotencyKey;
use BridgeWork\FlowCore\Shared\Money;
use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;
use JsonException;
use PDOException;

final readonly class RegisterSessionController
{
    public function __construct(private RegisterSessionService $registers)
    {
    }

    /** TenantContext must be resolved by trusted host authentication middleware. */
    public function handle(HttpRequest $request, TenantContext $context): HttpResponse
    {
        if (strlen($request->body) > 16384) {
            return HttpResponse::json(413, ['error' => 'Request too large.']);
        }

        try {
            $method = strtoupper($request->method);
            $path = rtrim($request->path, '/') ?: '/';
            if ($path === '/api/v1/register-sessions') {
                if ($method !== 'POST') return $this->methodNotAllowed('POST');
                return $this->open($request, $context);
            }
            if (preg_match('#\A/api/v1/register-sessions/([^/]+)/movements\z#', $path, $matches) === 1) {
                if ($method !== 'POST') return $this->methodNotAllowed('POST');
                return $this->movement($request, $context, rawurldecode($matches[1]));
            }
            if (preg_match('#\A/api/v1/register-sessions/([^/]+)/close\z#', $path, $matches) === 1) {
                if ($method !== 'POST') return $this->methodNotAllowed('POST');
                return $this->close($request, $context, rawurldecode($matches[1]));
            }

            return HttpResponse::json(404, ['error' => 'Not found.']);
        } catch (AuthorizationException) {
            return HttpResponse::json(403, ['error' => 'Operation is not permitted.']);
        } catch (DomainException) {
            return HttpResponse::json(409, ['error' => 'Register operation conflicts with current state.']);
        } catch (InvalidArgumentException) {
            return HttpResponse::json(422, ['error' => 'Register values are invalid.']);
        } catch (PDOException) {
            return HttpResponse::json(409, ['error' => 'Register operation conflicts with an existing record.']);
        }
    }

    private function open(HttpRequest $request, TenantContext $context): HttpResponse
    {
        $payload = $this->payload($request);
        if ($payload === null) return HttpResponse::json(400, ['error' => 'Invalid JSON request.']);
        $key = $this->idempotencyKey($request);
        if ($key === null) return HttpResponse::json(400, ['error' => 'A valid Idempotency-Key header is required.']);

        $session = $this->registers->open(
            $context->tenantId,
            $context->userId,
            $context->role,
            self::requiredString($payload, 'session_id'),
            self::requiredString($payload, 'register_id'),
            new Money(self::requiredInt($payload, 'opening_float_minor'), self::requiredString($payload, 'currency')),
            self::requiredDateTime($payload, 'opened_at'),
            $key,
        );

        return HttpResponse::json(201, ['register_session' => self::sessionPayload($session)]);
    }

    private function movement(HttpRequest $request, TenantContext $context, string $sessionId): HttpResponse
    {
        $payload = $this->payload($request);
        if ($payload === null) return HttpResponse::json(400, ['error' => 'Invalid JSON request.']);
        $key = $this->idempotencyKey($request);
        if ($key === null) return HttpResponse::json(400, ['error' => 'A valid Idempotency-Key header is required.']);

        $type = CashMovementType::tryFrom(self::requiredString($payload, 'type'));
        if ($type === null) return HttpResponse::json(422, ['error' => 'Unknown cash movement type.']);

        $session = $this->registers->recordMovement(
            $context->tenantId,
            $context->userId,
            $context->role,
            $sessionId,
            $type,
            new Money(self::requiredInt($payload, 'amount_minor'), self::requiredString($payload, 'currency')),
            self::requiredString($payload, 'reference'),
            self::requiredDateTime($payload, 'occurred_at'),
            $key,
        );

        return HttpResponse::json(200, ['register_session' => self::sessionPayload($session)]);
    }

    private function close(HttpRequest $request, TenantContext $context, string $sessionId): HttpResponse
    {
        $payload = $this->payload($request);
        if ($payload === null) return HttpResponse::json(400, ['error' => 'Invalid JSON request.']);
        $key = $this->idempotencyKey($request);
        if ($key === null) return HttpResponse::json(400, ['error' => 'A valid Idempotency-Key header is required.']);

        $session = $this->registers->close(
            $context->tenantId,
            $context->userId,
            $context->role,
            $sessionId,
            new Money(self::requiredInt($payload, 'counted_balance_minor'), self::requiredString($payload, 'currency')),
            self::requiredDateTime($payload, 'closed_at'),
            $key,
        );

        return HttpResponse::json(200, ['register_session' => self::sessionPayload($session)]);
    }

    /** @return array<string, mixed>|null */
    private function payload(HttpRequest $request): ?array
    {
        try {
            $decoded = json_decode($request->body, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }

    private function idempotencyKey(HttpRequest $request): ?IdempotencyKey
    {
        $header = $request->header('idempotency-key');
        if ($header === null) return null;
        try {
            return IdempotencyKey::fromString($header);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /** @param array<string, mixed> $payload */
    private static function requiredString(array $payload, string $key): string
    {
        $value = $payload[$key] ?? null;
        if (!is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException('A non-empty ' . $key . ' value is required.');
        }

        return trim($value);
    }

    /** @param array<string, mixed> $payload */
    private static function requiredInt(array $payload, string $key): int
    {
        $value = $payload[$key] ?? null;
        if (!is_int($value)) {
            throw new InvalidArgumentException('An integer ' . $key . ' value is required.');
        }

        return $value;
    }

    /** @param array<string, mixed> $payload */
    private static function requiredDateTime(array $payload, string $key): DateTimeImmutable
    {
        $value = self::requiredString($payload, $key);
        try {
            return new DateTimeImmutable($value);
        } catch (\Throwable $error) {
            throw new InvalidArgumentException('A valid ' . $key . ' date-time is required.', 0, $error);
        }
    }

    /** @return array<string, mixed> */
    private static function sessionPayload(CashRegisterSession $session): array
    {
        return [
            'id' => $session->id,
            'register_id' => $session->registerId,
            'opened_by' => $session->openedBy,
            'opened_at' => $session->openedAt->format(DATE_ATOM),
            'opening_float_minor' => $session->openingFloat->minor,
            'currency' => $session->openingFloat->currency,
            'movements' => array_map(static fn (CashRegisterMovement $movement): array => [
                'type' => $movement->type->value,
                'amount_minor' => $movement->amount->minor,
                'reference' => $movement->reference,
                'occurred_at' => $movement->occurredAt?->format(DATE_ATOM),
                'actor_id' => $movement->actorId,
            ], $session->movements),
            'expected_balance_minor' => $session->expectedBalance()->minor,
            'is_open' => $session->isOpen(),
            'closeout' => $session->closeout === null ? null : [
                'expected_balance_minor' => $session->closeout->expectedBalance->minor,
                'counted_balance_minor' => $session->closeout->countedBalance->minor,
                'variance_minor' => $session->closeout->variance->minor,
                'closed_at' => $session->closeout->closedAt->format(DATE_ATOM),
                'closed_by' => $session->closeout->closedBy,
            ],
            'version' => $session->version,
        ];
    }

    private function methodNotAllowed(string $allow): HttpResponse
    {
        return HttpResponse::json(405, ['error' => 'Method not allowed.'], ['Allow' => $allow]);
    }
}
