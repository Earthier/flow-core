<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Http;

use BridgeWork\FlowCore\Application\VisitService;
use BridgeWork\FlowCore\Authorization\AuthorizationException;
use BridgeWork\FlowCore\Identity\TenantContext;
use BridgeWork\FlowCore\Shared\IdempotencyKey;
use BridgeWork\FlowCore\Visit\Visit;
use BridgeWork\FlowCore\Visit\VisitStatus;
use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;
use JsonException;
use PDOException;

final readonly class VisitController
{
    public function __construct(private VisitService $visits)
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
            if ($path === '/api/v1/visits') {
                if ($method !== 'POST') return $this->methodNotAllowed('POST');
                return $this->open($request, $context);
            }
            if (preg_match('#\A/api/v1/visits/([^/]+)/status\z#', $path, $matches) === 1) {
                if ($method !== 'PATCH') return $this->methodNotAllowed('PATCH');
                return $this->transition($request, $context, rawurldecode($matches[1]));
            }

            return HttpResponse::json(404, ['error' => 'Not found.']);
        } catch (AuthorizationException) {
            return HttpResponse::json(403, ['error' => 'Operation is not permitted.']);
        } catch (DomainException) {
            return HttpResponse::json(409, ['error' => 'Visit operation conflicts with current state.']);
        } catch (InvalidArgumentException) {
            return HttpResponse::json(422, ['error' => 'Visit values are invalid.']);
        } catch (PDOException) {
            return HttpResponse::json(409, ['error' => 'Visit conflicts with an existing record.']);
        }
    }

    private function open(HttpRequest $request, TenantContext $context): HttpResponse
    {
        $payload = $this->payload($request);
        if ($payload === null) return HttpResponse::json(400, ['error' => 'Invalid JSON request.']);
        $key = $this->idempotencyKey($request);
        if ($key === null) return HttpResponse::json(400, ['error' => 'A valid Idempotency-Key header is required.']);

        $visit = $this->visits->openFromCheckedInAppointment(
            $context->tenantId,
            $context->userId,
            $context->role,
            self::requiredString($payload, 'visit_id'),
            self::requiredString($payload, 'appointment_id'),
            self::requiredDateTime($payload, 'checked_in_at'),
            $key,
        );

        return HttpResponse::json(201, ['visit' => self::visitPayload($visit)]);
    }

    private function transition(HttpRequest $request, TenantContext $context, string $visitId): HttpResponse
    {
        $payload = $this->payload($request);
        if ($payload === null) return HttpResponse::json(400, ['error' => 'Invalid JSON request.']);
        $key = $this->idempotencyKey($request);
        if ($key === null) return HttpResponse::json(400, ['error' => 'A valid Idempotency-Key header is required.']);

        $statusValue = self::requiredString($payload, 'status');
        $status = VisitStatus::tryFrom($statusValue);
        if ($status === null) return HttpResponse::json(422, ['error' => 'Unknown visit status.']);

        $visit = $this->visits->transition(
            $context->tenantId,
            $context->userId,
            $context->role,
            $visitId,
            $status,
            self::requiredDateTime($payload, 'occurred_at'),
            $key,
        );

        return HttpResponse::json(200, ['visit' => self::visitPayload($visit)]);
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
    private static function visitPayload(Visit $visit): array
    {
        return [
            'id' => $visit->id,
            'appointment_id' => $visit->appointmentId,
            'customer_id' => $visit->customerId,
            'status' => $visit->status->value,
            'checked_in_at' => $visit->checkedInAt->format(DATE_ATOM),
            'service_started_at' => $visit->serviceStartedAt?->format(DATE_ATOM),
            'service_completed_at' => $visit->serviceCompletedAt?->format(DATE_ATOM),
            'awaiting_payment_at' => $visit->awaitingPaymentAt?->format(DATE_ATOM),
            'completed_at' => $visit->completedAt?->format(DATE_ATOM),
            'voided_at' => $visit->voidedAt?->format(DATE_ATOM),
            'version' => $visit->version,
        ];
    }

    private function methodNotAllowed(string $allow): HttpResponse
    {
        return HttpResponse::json(405, ['error' => 'Method not allowed.'], ['Allow' => $allow]);
    }
}
