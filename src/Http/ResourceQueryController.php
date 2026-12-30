<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Http;

use BridgeWork\FlowCore\Application\ResourceQueryService;
use BridgeWork\FlowCore\Authorization\AuthorizationException;
use BridgeWork\FlowCore\Booking\Appointment;
use BridgeWork\FlowCore\Identity\TenantContext;
use BridgeWork\FlowCore\Visit\Visit;
use Throwable;

final readonly class ResourceQueryController
{
    public function __construct(private ResourceQueryService $queries)
    {
    }

    public function handle(HttpRequest $request, TenantContext $context): HttpResponse
    {
        if (strtoupper($request->method) !== 'GET') {
            return HttpResponse::json(405, ['error' => 'Method not allowed.'], ['Allow' => 'GET']);
        }

        $path = rtrim($request->path, '/') ?: '/';
        try {
            if (preg_match('#\\A/api/v1/bookings/([^/]+)\\z#', $path, $matches) === 1) {
                $appointment = $this->queries->findBooking(
                    $context->tenantId,
                    $context->userId,
                    $context->role,
                    rawurldecode($matches[1]),
                );
                return $appointment === null
                    ? HttpResponse::json(404, ['error' => 'Booking not found.'])
                    : HttpResponse::json(200, ['booking' => self::bookingPayload($appointment)]);
            }

            if (preg_match('#\\A/api/v1/visits/([^/]+)\\z#', $path, $matches) === 1) {
                $visit = $this->queries->findVisit(
                    $context->tenantId,
                    $context->userId,
                    $context->role,
                    rawurldecode($matches[1]),
                );
                return $visit === null
                    ? HttpResponse::json(404, ['error' => 'Visit not found.'])
                    : HttpResponse::json(200, ['visit' => self::visitPayload($visit)]);
            }

            return HttpResponse::json(404, ['error' => 'Not found.']);
        } catch (AuthorizationException) {
            return HttpResponse::json(403, ['error' => 'Operation is not permitted.']);
        }
    }

    /** @return array<string, mixed> */
    private static function bookingPayload(Appointment $appointment): array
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
}
