<?php

declare(strict_types=1);

namespace BridgeWork\\FlowCore\\Http;

use BridgeWork\\FlowCore\\Application\\DailyFinancialReportService;
use BridgeWork\\FlowCore\\Authorization\\AuthorizationException;
use BridgeWork\\FlowCore\\Identity\\TenantContext;
use InvalidArgumentException;

final readonly class DailyFinancialReportController
{
    public function __construct(private DailyFinancialReportService $reports) {}

    public function handle(HttpRequest $request, TenantContext $context): HttpResponse
    {
        if (strtoupper($request->method) !== 'GET') {
            return HttpResponse::json(405, ['error' => 'Method not allowed.'], ['Allow' => 'GET']);
        }
        $path = parse_url($request->path, PHP_URL_PATH) ?: '/';
        if ($path !== '/api/v1/reports/daily-financials') {
            return HttpResponse::json(404, ['error' => 'Not found.']);
        }
        $query = [];
        parse_str((string) (parse_url($request->path, PHP_URL_QUERY) ?? ''), $query);
        if (!is_string($query['from'] ?? null) || !is_string($query['to'] ?? null)) {
            return HttpResponse::json(422, ['error' => 'Both from and to RFC 3339 date-times are required.']);
        }

        try {
            return HttpResponse::json(200, ['report' => $this->reports->dailySummary(
                $context->tenantId, $context->userId, $context->role, $query['from'], $query['to']
            )]);
        } catch (AuthorizationException) {
            return HttpResponse::json(403, ['error' => 'Operation is not permitted.']);
        } catch (InvalidArgumentException) {
            return HttpResponse::json(422, ['error' => 'Report date range is invalid.']);
        }
    }
}
