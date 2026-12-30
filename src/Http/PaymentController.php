<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Http;

use BridgeWork\FlowCore\Application\PaymentService;
use BridgeWork\FlowCore\Authorization\AuthorizationException;
use BridgeWork\FlowCore\Cashier\CapturedPayment;
use BridgeWork\FlowCore\Cashier\PaymentMethod;
use BridgeWork\FlowCore\Cashier\Refund;
use BridgeWork\FlowCore\Identity\TenantContext;
use BridgeWork\FlowCore\Ports\VisitInvoiceRepository;
use BridgeWork\FlowCore\Shared\IdempotencyKey;
use BridgeWork\FlowCore\Shared\Money;
use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;
use JsonException;
use PDOException;

final readonly class PaymentController
{
    public function __construct(
        private PaymentService $payments,
        private VisitInvoiceRepository $invoices,
    ) {
    }

    /**
     * Provider payment/refund calls must already be confirmed by the host before
     * these endpoints are invoked. No card data or provider secrets are accepted.
     */
    public function handle(HttpRequest $request, TenantContext $context): HttpResponse
    {
        if (strlen($request->body) > 16384) {
            return HttpResponse::json(413, ['error' => 'Request too large.']);
        }

        try {
            $method = strtoupper($request->method);
            $path = rtrim($request->path, '/') ?: '/';
            if ($path === '/api/v1/payments/capture') {
                if ($method !== 'POST') return $this->methodNotAllowed('POST');
                return $this->capture($request, $context);
            }
            if (preg_match('#\A/api/v1/payments/([^/]+)/refunds\z#', $path, $matches) === 1) {
                if ($method !== 'POST') return $this->methodNotAllowed('POST');
                return $this->refund($request, $context, rawurldecode($matches[1]));
            }

            return HttpResponse::json(404, ['error' => 'Not found.']);
        } catch (AuthorizationException) {
            return HttpResponse::json(403, ['error' => 'Operation is not permitted.']);
        } catch (DomainException) {
            return HttpResponse::json(409, ['error' => 'Payment operation conflicts with current invoice or settlement state.']);
        } catch (InvalidArgumentException) {
            return HttpResponse::json(422, ['error' => 'Payment values are invalid.']);
        } catch (PDOException) {
            return HttpResponse::json(409, ['error' => 'Payment operation conflicts with an existing record.']);
        }
    }

    private function capture(HttpRequest $request, TenantContext $context): HttpResponse
    {
        $this->payments->assertCanCapture($context->tenantId, $context->userId, $context->role);
        $payload = $this->payload($request);
        if ($payload === null) return HttpResponse::json(400, ['error' => 'Invalid JSON request.']);
        $key = $this->idempotencyKey($request);
        if ($key === null) return HttpResponse::json(400, ['error' => 'A valid Idempotency-Key header is required.']);

        $visitId = self::requiredString($payload, 'visit_id');
        $invoice = $this->invoices->findForVisit($context->tenantId, $visitId);
        if ($invoice === null) return HttpResponse::json(409, ['error' => 'A finalized invoice is required before payment capture.']);

        $paymentMethod = PaymentMethod::tryFrom(self::requiredString($payload, 'method'));
        if ($paymentMethod === null) return HttpResponse::json(422, ['error' => 'Unknown payment method.']);

        $payment = $this->payments->capture(
            $context->tenantId,
            $context->userId,
            $context->role,
            self::requiredString($payload, 'payment_id'),
            $visitId,
            self::requiredString($payload, 'payment_reference'),
            $invoice->amountDue,
            new Money(self::requiredInt($payload, 'amount_paid_minor'), self::requiredString($payload, 'currency')),
            $paymentMethod,
            self::requiredDateTime($payload, 'captured_at'),
            $key,
            self::optionalString($payload, 'register_session_id'),
        );

        return HttpResponse::json(201, ['payment' => self::paymentPayload($payment)]);
    }

    private function refund(HttpRequest $request, TenantContext $context, string $paymentId): HttpResponse
    {
        $this->payments->assertCanRefund($context->tenantId, $context->userId, $context->role);
        $payload = $this->payload($request);
        if ($payload === null) return HttpResponse::json(400, ['error' => 'Invalid JSON request.']);
        $key = $this->idempotencyKey($request);
        if ($key === null) return HttpResponse::json(400, ['error' => 'A valid Idempotency-Key header is required.']);

        $refund = $this->payments->refund(
            $context->tenantId,
            $context->userId,
            $context->role,
            self::requiredString($payload, 'refund_id'),
            $paymentId,
            new Money(self::requiredInt($payload, 'amount_minor'), self::requiredString($payload, 'currency')),
            self::requiredString($payload, 'reason'),
            self::requiredDateTime($payload, 'refunded_at'),
            $key,
            self::optionalString($payload, 'register_session_id'),
        );

        return HttpResponse::json(201, ['refund' => self::refundPayload($refund)]);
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
    private static function optionalString(array $payload, string $key): ?string
    {
        $value = $payload[$key] ?? null;
        if ($value === null) return null;
        if (!is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException('A non-empty string or null is required for ' . $key . '.');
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
    private static function paymentPayload(CapturedPayment $payment): array
    {
        return [
            'id' => $payment->id,
            'visit_id' => $payment->visitId,
            'reference' => $payment->reference,
            'amount_minor' => $payment->amount->minor,
            'currency' => $payment->amount->currency,
            'method' => $payment->method->value,
            'captured_at' => $payment->capturedAt->format(DATE_ATOM),
            'actor_id' => $payment->actorId,
            'tendered_minor' => $payment->tenderedMinor,
            'change_minor' => $payment->changeMinor,
        ];
    }

    /** @return array<string, mixed> */
    private static function refundPayload(Refund $refund): array
    {
        return [
            'id' => $refund->id,
            'original_payment_reference' => $refund->originalPaymentReference,
            'amount_minor' => $refund->amount->minor,
            'currency' => $refund->amount->currency,
            'refunded_at' => $refund->refundedAt->format(DATE_ATOM),
            'reason' => $refund->reason,
        ];
    }

    private function methodNotAllowed(string $allow): HttpResponse
    {
        return HttpResponse::json(405, ['error' => 'Method not allowed.'], ['Allow' => $allow]);
    }
}
