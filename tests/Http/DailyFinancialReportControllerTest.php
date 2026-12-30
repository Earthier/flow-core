<?php

declare(strict_types=1);

namespace BridgeWork\\FlowCore\\Tests\\Http;

use BridgeWork\\FlowCore\\Application\\DailyFinancialReportService;
use BridgeWork\\FlowCore\\Authorization\\CapabilityPolicy;
use BridgeWork\\FlowCore\\Http\\DailyFinancialReportController;
use BridgeWork\\FlowCore\\Http\\HttpRequest;
use BridgeWork\\FlowCore\\Identity\\TenantContext;
use BridgeWork\\FlowCore\\Ports\\DailyFinancialReportRepository;
use PHPUnit\\Framework\\TestCase;

final class DailyFinancialReportControllerTest extends TestCase
{
    public function testReturnsTenantScopedDailySummaryInUtc(): void
    {
        $reports = $this->createMock(DailyFinancialReportRepository::class);
        $reports->expects(self::once())->method('dailySummary')->with('tenant-a', 1798588800000000, 1798675200000000)
            ->willReturn([['date' => '2026-12-30', 'currency' => 'EGP', 'captured_minor' => 15000, 'refunded_minor' => 2000, 'net_collected_minor' => 13000, 'payment_count' => 2, 'refund_count' => 1, 'payment_methods' => ['cash' => 10000, 'card' => 5000]]]);
        $controller = new DailyFinancialReportController(new DailyFinancialReportService($reports, new CapabilityPolicy(['manager' => ['report.read']])));
        $response = $controller->handle(new HttpRequest('GET', '/api/v1/reports/daily-financials?from=2026-12-30T00:00:00Z&to=2026-12-31T00:00:00Z'), new TenantContext('tenant-a', 'manager-a', 'manager'));
        self::assertSame(200, $response->status);
        self::assertStringContainsString('"net_collected_minor":13000', $response->body);
        self::assertStringContainsString('"timezone":"UTC"', $response->body);
    }

    public function testRequiresReportReadCapability(): void
    {
        $reports = $this->createMock(DailyFinancialReportRepository::class);
        $reports->expects(self::never())->method('dailySummary');
        $controller = new DailyFinancialReportController(new DailyFinancialReportService($reports, new CapabilityPolicy(['cashier' => ['payment.read']])));
        $response = $controller->handle(new HttpRequest('GET', '/api/v1/reports/daily-financials?from=2026-12-30T00:00:00Z&to=2026-12-31T00:00:00Z'), new TenantContext('tenant-a', 'cashier-a', 'cashier'));
        self::assertSame(403, $response->status);
    }

    public function testRejectsMissingTimezoneAndRangesOver31Days(): void
    {
        $reports = $this->createMock(DailyFinancialReportRepository::class);
        $reports->expects(self::never())->method('dailySummary');
        $controller = new DailyFinancialReportController(new DailyFinancialReportService($reports, new CapabilityPolicy(['manager' => ['report.read']])));
        $context = new TenantContext('tenant-a', 'manager-a', 'manager');
        self::assertSame(422, $controller->handle(new HttpRequest('GET', '/api/v1/reports/daily-financials?from=2026-12-30T00:00:00&to=2026-12-31T00:00:00Z'), $context)->status);
        self::assertSame(422, $controller->handle(new HttpRequest('GET', '/api/v1/reports/daily-financials?from=2026-12-01T00:00:00Z&to=2027-01-02T00:00:00Z'), $context)->status);
    }

    public function testRejectsNonGetAndUnknownRoutes(): void
    {
        $reports = $this->createMock(DailyFinancialReportRepository::class);
        $controller = new DailyFinancialReportController(new DailyFinancialReportService($reports, new CapabilityPolicy(['manager' => ['report.read']])));
        $context = new TenantContext('tenant-a', 'manager-a', 'manager');
        self::assertSame(405, $controller->handle(new HttpRequest('POST', '/api/v1/reports/daily-financials'), $context)->status);
        self::assertSame(404, $controller->handle(new HttpRequest('GET', '/api/v1/reports/unknown?from=2026-12-30T00:00:00Z&to=2026-12-31T00:00:00Z'), $context)->status);
    }
}
