<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Http;

use BridgeWork\FlowCore\Application\VisitInvoiceService;
use BridgeWork\FlowCore\Authorization\AuthorizationException;
use BridgeWork\FlowCore\Cashier\VisitInvoice;
use BridgeWork\FlowCore\Identity\TenantContext;
use BridgeWork\FlowCore\Shared\IdempotencyKey;
use BridgeWork\FlowCore\Shared\Money;
use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;
use JsonException;
use PDOException;

final readonly class VisitInvoiceController
{
    public function __construct(private VisitInvoiceService $invoices)
    {
    }

    /** The host must calculate the authoritative total from trusted business data. */
    public function handle(HttpRequest $request, TenantContext $context): HttpResponse
    {
        if (strlen($request->body) > 16384) {
            return HttpResponse::json(413, ['error' => 'Request too large.']);
        }

        try {
            $path = rtrim($request->path, '/') ?: '/';
            if (preg_match('#\\A/api/v1/visits/([^/]+)/invoice\\z#', $path, $matches) !== 1) {
                return HttpResponse::json(404, ['error' => 'Not found.']);
            }
            if (strtoupper($request->method) !== 'POST') {
                return HttpResponse::json(405, ['error' => 'Method not allowed.'], ['Allow' => 'POST']);
            }

            $this->invoices->assertCanFinalize($context->tenantId, $context->userId, $context->role);
            try {
                $payload = json_decode($request->body, true, 32, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                return HttpResponse::json(400, ['error' => 'Invalid JSON request.']);
            }
            if (!is_array($payload)) return HttpResponse::json(400, ['error' => 'Invalid JSON request.']);

            $header = $request->header('idempotency-key');
            if ($header === null) return HttpResponse::json(400, ['error' => 'A valid Idempotency-Key header is required.']);
            $key = IdempotencyKey::fromString($header);

            $minor = $payload['amount_due_minor'] ?? null;
            if (!is_int($minor)) return HttpResponse::json(400, ['error' => 'amount_due_minor must be an integer.']);
            $currency = $payload['currency'] ?? null;
            if (!is_string($currency) || trim($currency) === '') {
                return HttpResponse::json(400, ['error' => 'A currency code is required.']);
            }
            $issuedAtValue = $payload['issued_at'] ?? null;
            if (!is_string($issuedAtValue) || trim($issuedAtValue) === '') {
                return HttpResponse::json(400, ['error' => 'A valid issued_at date-time is required.']);
            }

            try {
                $issuedAt = new DateTimeImmutable($issuedAtValue);
            } catch (\\Throwable $error) {
                throw new InvalidArgumentException('Invalid invoice date-time.', 0, $error);
            }

            $invoice = $this->invoices->finalize(
                $context->tenantId,
                $context->userId,
                $context->role,
                rawurldecode($matches[1]),
                new Money($minor, trim($currency)),
                $issuedAt,
                $key,
            );

            return HttpResponse::json(201, ['invoice' => self::invoicePayload($invoice)]);
        } catch (AuthorizationException) {
            return HttpResponse::json(403, ['error' => 'Operation is not permitted.']);
        } catch (DomainException) {
            return HttpResponse::json(409, ['error' => 'Invoice operation conflicts with current visit or invoice state.']);
        } catch (InvalidArgumentException) {
            return HttpResponse::json(422, ['error' => 'Invoice values are invalid.']);
        } catch (PDOException) {
            return HttpResponse::json(409, ['error' => 'Invoice conflicts with an existing record.']);
        }
    }

    /** @return array<string, mixed> */
    private static function invoicePayload(VisitInvoice $invoice): array
    {
        return [
            'visit_id' => $invoice->visitId,
            'amount_due_minor' => $invoice->amountDue->minor,
            'currency' => $invoice->amountDue->currency,
            'issued_at' => $invoice->issuedAt->format(DATE_ATOM),
        ];
    }
}
