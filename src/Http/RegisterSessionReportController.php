<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Http;

use BridgeWork\FlowCore\Application\RegisterSessionReportService;
use BridgeWork\FlowCore\Authorization\AuthorizationException;
use BridgeWork\FlowCore\Identity\TenantContext;
use InvalidArgumentException;

final readonly class RegisterSessionReportController
{
    public function __construct(private RegisterSessionReportService $reports) {}

    public function handle(HttpRequest $request, TenantContext $context): HttpResponse
    {
        if (strtoupper($request->method) !== 'GET') {
            return HttpResponse::json(405, ['error' => 'Method not allowed.'], ['Allow' => 'GET']);
        }
        $path = parse_url($request->path, PHP_URL_PATH) ?: '/';
        if ($path !== '/api/v1/reports/register-sessions') {
            return HttpResponse::json(404, ['error' => 'Not found.']);
        }
        $query = [];
        parse_str((string) (parse_url($request->path, PHP_URL_QUERY) ?? ''), $query);
        if (!is_string($query['from'] ?? null) || !is_string($query['to'] ?? null)) {
            return HttpResponse::json(422, ['error' => 'Both from and to RFC 3339 date-times are required.']);
        }
        $limit = filter_var($query['limit'] ?? '25', FILTER_VALIDATE_INT);
        $offset = filter_var($query['offset'] ?? '0', FILTER_VALIDATE_INT);
        if ($limit === false || $offset === false) {
            return HttpResponse::json(422, ['error' => 'Pagination values are invalid.']);
        }
        try {
            return HttpResponse::json(200, ['report' => $this->reports->sessionSummary(
                $context->tenantId, $context->userId, $context->role,
                $query['from'], $query['to'], $limit, $offset
            )]);
        } catch (AuthorizationException) {
            return HttpResponse::json(403, ['error' => 'Operation is not permitted.']);
        } catch (InvalidArgumentException) {
            return HttpResponse::json(422, ['error' => 'Report parameters are invalid.']);
        }
    }
}
