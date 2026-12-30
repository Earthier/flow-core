<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Http;

use BridgeWork\FlowCore\Application\ResourceListService;
use BridgeWork\FlowCore\Authorization\AuthorizationException;
use BridgeWork\FlowCore\Booking\BookingStatus;
use BridgeWork\FlowCore\Identity\TenantContext;
use BridgeWork\FlowCore\Visit\VisitStatus;

final readonly class ResourceListController
{
    public function __construct(private ResourceListService $lists) {}

    public function handle(HttpRequest $request, TenantContext $context): HttpResponse
    {
        if (strtoupper($request->method) !== 'GET') {
            return HttpResponse::json(405, ['error' => 'Method not allowed.'], ['Allow' => 'GET']);
        }

        $path = parse_url($request->path, PHP_URL_PATH) ?: '/';
        $query = [];
        parse_str((string) (parse_url($request->path, PHP_URL_QUERY) ?? ''), $query);
        $kind = match (rtrim($path, '/')) {
            '/api/v1/bookings' => 'booking',
            '/api/v1/visits' => 'visit',
            default => null,
        };
        if ($kind === null) return HttpResponse::json(404, ['error' => 'Not found.']);

        $statusClass = $kind === 'booking' ? BookingStatus::class : VisitStatus::class;
        $status = isset($query['status']) && is_string($query['status']) ? $query['status'] : null;
        if ($status !== null && $statusClass::tryFrom($status) === null) {
            return HttpResponse::json(422, ['error' => 'Invalid status filter.']);
        }

        $limit = self::integer($query['limit'] ?? '25', 1, 100);
        $offset = self::integer($query['offset'] ?? '0', 0, 1000000);
        if ($limit === null || $offset === null) {
            return HttpResponse::json(422, ['error' => 'Pagination values are invalid. Limit must be 1–100 and offset must be 0–1000000.']);
        }

        try {
            $result = $kind === 'booking'
                ? $this->lists->bookings($context->tenantId, $context->userId, $context->role, $status, $limit, $offset)
                : $this->lists->visits($context->tenantId, $context->userId, $context->role, $status, $limit, $offset);

            return HttpResponse::json(200, [
                $kind === 'booking' ? 'bookings' : 'visits' => $result['items'],
                'pagination' => [
                    'total' => $result['total'],
                    'limit' => $limit,
                    'offset' => $offset,
                    'has_more' => $offset + count($result['items']) < $result['total'],
                ],
            ]);
        } catch (AuthorizationException) {
            return HttpResponse::json(403, ['error' => 'Operation is not permitted.']);
        }
    }

    private static function integer(mixed $value, int $minimum, int $maximum): ?int
    {
        if (!is_string($value) && !is_int($value)) return null;
        $parsed = filter_var($value, FILTER_VALIDATE_INT);
        return $parsed !== false && $parsed >= $minimum && $parsed <= $maximum ? $parsed : null;
    }
}
