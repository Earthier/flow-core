<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Http;

use BridgeWork\FlowCore\Application\BookingService;
use BridgeWork\FlowCore\Authorization\AuthorizationException;
use BridgeWork\FlowCore\Booking\Appointment;
use BridgeWork\FlowCore\Booking\BookingRequest;
use BridgeWork\FlowCore\Booking\BookingStatus;
use BridgeWork\FlowCore\Booking\TimeRange;
use BridgeWork\FlowCore\Identity\TenantContext;
use BridgeWork\FlowCore\Ports\ServiceCatalogRepository;
use BridgeWork\FlowCore\Shared\IdempotencyKey;
use BridgeWork\FlowCore\Shared\Money;
use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;
use JsonException;
use PDOException;

final readonly class BookingController
{
    public function __construct(
        private BookingService $bookings,
        private ServiceCatalogRepository $services,
    ) {
    }

    /**
     * TenantContext must be resolved by trusted authentication middleware.
     * Every command requires an Idempotency-Key header.
     */
    public function handle(HttpRequest $request, TenantContext $context): HttpResponse
    {
        if (strlen($request->body) > 16384) {
            return HttpResponse::json(413, ['error' => 'Request too large.']);
        }

        try {
            $method = strtoupper($request->method);
            $path = rtrim($request->path, '/') ?: '/';

            if ($path === '/api/v1/bookings') {
                if ($method !== 'POST') return $this->methodNotAllowed('POST');
                return $this->create($request, $context);
            }
            if (preg_match('#\A/api/v1/bookings/([^/]+)/status\z#', $path, $matches) === 1) {
                if ($method !== 'PATCH') return $this->methodNotAllowed('PATCH');
                return $this->transition($request, $context, rawurldecode($matches[1]));
            }
            if (preg_match('#\A/api/v1/bookings/([^/]+)/reschedule\z#', $path, $matches) === 1) {
                if ($method !== 'PUT') return $this->methodNotAllowed('PUT');
                return $this->reschedule($request, $context, rawurldecode($matches[1]));
            }

            return HttpResponse::json(404, ['error' => 'Not found.']);
        } catch (AuthorizationException) {
            return HttpResponse::json(403, ['error' => 'Operation is not permitted.']);
        } catch (DomainException) {
            return HttpResponse::json(409, ['error' => 'Booking operation conflicts with current state or availability.']);
        } catch (InvalidArgumentException) {
            return HttpResponse::json(422, ['error' => 'Booking values are invalid.']);
        } catch (PDOException) {
            return HttpResponse::json(409, ['error' => 'Booking conflicts with an existing record.']);
        }
    }

    private function create(HttpRequest $request, TenantContext $context): HttpResponse
    {
        $payload = $this->payload($request);
        if ($payload === null) return HttpResponse::json(400, ['error' => 'Invalid JSON request.']);
        $key = $this->idempotencyKey($request);
        if ($key === null) return HttpResponse::json(400, ['error' => 'A valid Idempotency-Key header is required.']);

        $this->bookings->assertCanCreate($context->tenantId, $context->userId, $context->role);
        $serviceId = self::requiredString($payload, 'service_id');
        $service = $this->services->findForTenant($context->tenantId, $serviceId);
        if ($service === null) return HttpResponse::json(404, ['error' => 'Service not found.']);

        $staffId = $payload['staff_id'] ?? null;
        if ($staffId !== null && !is_string($staffId)) {
            return HttpResponse::json(400, ['error' => 'Invalid staff_id.']);
        }

        $quotedPrice = null;
        if (array_key_exists('quoted_price_minor', $payload)) {
            if (!is_int($payload['quoted_price_minor'])) {
                return HttpResponse::json(400, ['error' => 'quoted_price_minor must be an integer.']);
            }
            $quotedPrice = new Money($payload['quoted_price_minor'], $service->basePrice->currency);
        }

        $bookingRequest = BookingRequest::forService(
            self::requiredString($payload, 'customer_id'),
            $service,
            $staffId,
            self::requiredDateTime($payload, 'starts_at'),
            $quotedPrice,
        );
        $appointment = $this->bookings->create(
            $context->tenantId,
            $context->userId,
            $context->role,
            self::requiredString($payload, 'appointment_id'),
            $bookingRequest,
            $key,
        );

        return HttpResponse::json(201, ['appointment' => self::appointmentPayload($appointment)]);
    }

    private function transition(HttpRequest $request, TenantContext $context, string $appointmentId): HttpResponse
    {
        $payload = $this->payload($request);
        if ($payload === null) return HttpResponse::json(400, ['error' => 'Invalid JSON request.']);
        $key = $this->idempotencyKey($request);
        if ($key === null) return HttpResponse::json(400, ['error' => 'A valid Idempotency-Key header is required.']);

        $statusValue = self::requiredString($payload, 'status');
        $status = BookingStatus::tryFrom($statusValue);
        if ($status === null) return HttpResponse::json(422, ['error' => 'Unknown booking status.']);

        $appointment = $this->bookings->transition(
            $context->tenantId,
            $context->userId,
            $context->role,
            $appointmentId,
            $status,
            $key,
        );

        return HttpResponse::json(200, ['appointment' => self::appointmentPayload($appointment)]);
    }

    private function reschedule(HttpRequest $request, TenantContext $context, string $appointmentId): HttpResponse
    {
        $payload = $this->payload($request);
        if ($payload === null) return HttpResponse::json(400, ['error' => 'Invalid JSON request.']);
        $key = $this->idempotencyKey($request);
        if ($key === null) return HttpResponse::json(400, ['error' => 'A valid Idempotency-Key header is required.']);

        $range = new TimeRange(
            self::requiredDateTime($payload, 'starts_at'),
            self::requiredDateTime($payload, 'ends_at'),
        );
        $appointment = $this->bookings->reschedule(
            $context->tenantId,
            $context->userId,
            $context->role,
            $appointmentId,
            $range,
            $key,
        );

        return HttpResponse::json(200, ['appointment' => self::appointmentPayload($appointment)]);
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
    private static function appointmentPayload(Appointment $appointment): array
    {
        return [
            'id' => $appointment->id,
            'customer_id' => $appointment->customerId,
            'service_id' => $appointment->serviceId,
            'staff_id' => $appointment->staffId,
            'starts_at' => $appointment->scheduledTime->start->format(DATE_ATOM),
            'ends_at' => $appointment->scheduledTime->end->format(DATE_ATOM),
            'quoted_price_minor' => $appointment->quotedPrice->minor,
            'currency' => $appointment->quotedPrice->currency,
            'status' => $appointment->status->value,
            'version' => $appointment->version,
        ];
    }

    private function methodNotAllowed(string $allow): HttpResponse
    {
        return HttpResponse::json(405, ['error' => 'Method not allowed.'], ['Allow' => $allow]);
    }
}
