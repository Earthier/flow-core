<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Tests\Http;

use BridgeWork\FlowCore\Application\FinancialQueryService;
use BridgeWork\FlowCore\Authorization\CapabilityPolicy;
use BridgeWork\FlowCore\Http\FinancialQueryController;
use BridgeWork\FlowCore\Http\HttpRequest;
use BridgeWork\FlowCore\Identity\TenantContext;
use BridgeWork\FlowCore\Ports\FinancialHistoryRepository;
use PHPUnit\Framework\TestCase;

final class FinancialQueryControllerTest extends TestCase
{
    public function testInvoiceReadUsesTenantFromTrustedContext(): void
    {
        $history = $this->createMock(FinancialHistoryRepository::class);
        $history->expects(self::once())->method('findInvoice')->with('tenant-a', 'visit-a')
            ->willReturn(['visit_id' => 'visit-a', 'amount_due_minor' => 12500, 'currency' => 'EGP', 'issued_at' => '2026-12-30T10:00:00+00:00']);
        $controller = new FinancialQueryController(new FinancialQueryService($history, new CapabilityPolicy(['manager' => ['invoice.read']])));
        $response = $controller->handle(new HttpRequest('GET', '/api/v1/visits/visit-a/invoice'), new TenantContext('tenant-a', 'manager-a', 'manager'));
        self::assertSame(200, $response->status);
        self::assertStringContainsString('"amount_due_minor":12500', $response->body);
    }

    public function testPaymentHistoryIsPaginatedAndAuthorizedSeparately(): void
    {
        $history = $this->createMock(FinancialHistoryRepository::class);
        $history->expects(self::once())->method('listPayments')->with('tenant-a', 'manager-a', 'manager', 'visit-a', 10, 20)
            ->willReturn(['items' => [['id' => 'payment-a', 'amount_minor' => 5000]], 'total' => 31]);
        $controller = new FinancialQueryController(new FinancialQueryService($history, new CapabilityPolicy(['manager' => ['payment.read']])));
        $response = $controller->handle(new HttpRequest('GET', '/api/v1/visits/visit-a/payments?limit=10&offset=20'), new TenantContext('tenant-a', 'manager-a', 'manager'));
        self::assertSame(200, $response->status);
        self::assertStringContainsString('"has_more":true', $response->body);
        self::assertStringContainsString('"total":31', $response->body);
    }

    public function testRefundHistoryIsPaginated(): void
    {
        $history = $this->createMock(FinancialHistoryRepository::class);
        $history->expects(self::once())->method('listRefunds')->with('tenant-a', 'manager-a', 'manager', 'payment-a', 25, 0)
            ->willReturn(['items' => [['id' => 'refund-a', 'reason' => 'Adjustment']], 'total' => 1]);
        $controller = new FinancialQueryController(new FinancialQueryService($history, new CapabilityPolicy(['manager' => ['payment.read']])));
        $response = $controller->handle(new HttpRequest('GET', '/api/v1/payments/payment-a/refunds'), new TenantContext('tenant-a', 'manager-a', 'manager'));
        self::assertSame(200, $response->status);
        self::assertStringContainsString('"reason":"Adjustment"', $response->body);
    }

    public function testInvalidPaginationAndMissingPermissionsAreRejected(): void
    {
        $history = $this->createMock(FinancialHistoryRepository::class);
        $history->expects(self::never())->method('listPayments');
        $controller = new FinancialQueryController(new FinancialQueryService($history, new CapabilityPolicy(['cashier' => []])));
        $context = new TenantContext('tenant-a', 'cashier-a', 'cashier');
        self::assertSame(422, $controller->handle(new HttpRequest('GET', '/api/v1/visits/visit-a/payments?limit=101'), $context)->status);
        self::assertSame(403, $controller->handle(new HttpRequest('GET', '/api/v1/visits/visit-a/payments'), $context)->status);
    }
}
