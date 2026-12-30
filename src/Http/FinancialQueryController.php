<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Http;

use BridgeWork\FlowCore\Application\FinancialQueryService;
use BridgeWork\FlowCore\Authorization\AuthorizationException;
use BridgeWork\FlowCore\Identity\TenantContext;

final readonly class FinancialQueryController
{
    public function __construct(private FinancialQueryService $queries) {}

    public function handle(HttpRequest $request, TenantContext $context): HttpResponse
    {
        if (strtoupper($request->method) !== 'GET') {
            return HttpResponse::json(405, ['error' => 'Method not allowed.'], ['Allow' => 'GET']);
        }
        $path = parse_url($request->path, PHP_URL_PATH) ?: '/';
        $query = [];
        parse_str((string) (parse_url($request->path, PHP_URL_QUERY) ?? ''), $query);
        $limit = self::integer($query['limit'] ?? '25', 1, 100);
        $offset = self::integer($query['offset'] ?? '0', 0, 1000000);
        if ($limit === null || $offset === null) {
            return HttpResponse::json(422, ['error' => 'Pagination values are invalid. Limit must be 1–100 and offset must be 0–1000000.']);
        }

        try {
            if (preg_match('#\\A/api/v1/visits/([^/]+)/invoice\\z#', $path, $matches) === 1) {
                $invoice = $this->queries->invoice($context->tenantId, $context->userId, $context->role, rawurldecode($matches[1]));
                return $invoice === null ? HttpResponse::json(404, ['error' => 'Invoice not found.']) : HttpResponse::json(200, ['invoice' => $invoice]);
            }
            if (preg_match('#\\A/api/v1/visits/([^/]+)/payments\\z#', $path, $matches) === 1) {
                $result = $this->queries->payments($context->tenantId, $context->userId, $context->role, rawurldecode($matches[1]), $limit, $offset);
                return HttpResponse::json(200, ['payments' => $result['items'], 'pagination' => self::pagination($result['total'], count($result['items']), $limit, $offset)]);
            }
            if (preg_match('#\\A/api/v1/payments/([^/]+)/refunds\\z#', $path, $matches) === 1) {
                $result = $this->queries->refunds($context->tenantId, $context->userId, $context->role, rawurldecode($matches[1]), $limit, $offset);
                return HttpResponse::json(200, ['refunds' => $result['items'], 'pagination' => self::pagination($result['total'], count($result['items']), $limit, $offset)]);
            }
            return HttpResponse::json(404, ['error' => 'Not found.']);
        } catch (AuthorizationException) {
            return HttpResponse::json(403, ['error' => 'Operation is not permitted.']);
        }
    }

    /** @return array<string,int|bool> */
    private static function pagination(int $total, int $count, int $limit, int $offset): array
    {
        return ['total' => $total, 'limit' => $limit, 'offset' => $offset, 'has_more' => $offset + $count < $total];
    }

    private static function integer(mixed $value, int $minimum, int $maximum): ?int
    {
        if (!is_string($value) && !is_int($value)) return null;
        $parsed = filter_var($value, FILTER_VALIDATE_INT);
        return $parsed !== false && $parsed >= $minimum && $parsed <= $maximum ? $parsed : null;
    }
}
