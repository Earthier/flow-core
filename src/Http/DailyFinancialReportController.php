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
        if ($path !== '/api/v1/reports/daily-financial-summary') {
            return HttpResponse::json(404, ['error' => 'Not found.']);
        }
        $query = [];
        parse_str((string) (parse_url($request->path, PHP_URL_QUERY) ?? ''), $query);
        if (!isset($query['date']) || !is_string($query['date'])) {
            return HttpResponse::json(422, ['error' => 'A date query parameter in YYYY-MM-DD format is required.']);
        }

        try {
            return HttpResponse::json(200, $this->reports->summarize(
                $context->tenantId,
                $context->userId,
                $context->role,
                $query['date'],
            ));
        } catch (AuthorizationException) {
            return HttpResponse::json(403, ['error' => 'Operation is not permitted.']);
        } catch (InvalidArgumentException) {
            return HttpResponse::json(422, ['error' => 'Report date is invalid. Use YYYY-MM-DD.']);
        }
    }
}
