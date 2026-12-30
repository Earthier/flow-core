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
    public function testReturnsCurrencySeparatedDailySummaryUsingTrustedTenant(): void
    {
        $repository = $this->createMock(DailyFinancialReportRepository::class);
        $repository->expects(self::once())->method('summarize')->with(
            'tenant-a',
            1798588800000000,
            1798675200000000
        )->willReturn([
            'payments' => [
                ['currency' => 'EGP', 'method' => 'cash', 'total_minor' => 12000, 'count' => 2],
                ['currency' => 'USD', 'method' => 'card', 'total_minor' => 500, 'count' => 1],
            ],
            'refunds' => [['currency' => 'EGP', 'total_minor' => 2000, 'count' => 1]],
        ]);
        $controller = new DailyFinancialReportController(new DailyFinancialReportService(
            $repository,
            new CapabilityPolicy(['manager' => ['report.read']])
        ));
        $response = $controller->handle(
            new HttpRequest('GET', '/api/v1/reports/daily-financial-summary?date=2026-12-30'),
            new TenantContext('tenant-a', 'manager-a', 'manager')
        );
        self::assertSame(200, $response->status);
        self::assertStringContainsString('"net_collected_minor":10000', $response->body);
        self::assertStringContainsString('"currency":"USD"', $response->body);
        self::assertStringContainsString('"currency":"EGP"', $response->body);
    }

    public function testRejectsInvalidDateAndMissingPermission(): void
    {
        $repository = $this->createMock(DailyFinancialReportRepository::class);
        $repository->expects(self::never())->method('summarize');
        $controller = new DailyFinancialReportController(new DailyFinancialReportService(
            $repository,
            new CapabilityPolicy(['cashier' => []])
        ));
        $context = new TenantContext('tenant-a', 'cashier-a', 'cashier');
        self::assertSame(422, $controller->handle(new HttpRequest('GET', '/api/v1/reports/daily-financial-summary?date=2026-02-30'), new TenantContext('tenant-a', 'manager-a', 'manager'))->status);
        self::assertSame(403, $controller->handle(new HttpRequest('GET', '/api/v1/reports/daily-financial-summary?date=2026-12-30'), $context)->status);
    }

    public function testRequiresDateAndGetMethod(): void
    {
        $repository = $this->createMock(DailyFinancialReportRepository::class);
        $controller = new DailyFinancialReportController(new DailyFinancialReportService(
            $repository,
            new CapabilityPolicy(['manager' => ['report.read']])
        ));
        $context = new TenantContext('tenant-a', 'manager-a', 'manager');
        self::assertSame(422, $controller->handle(new HttpRequest('GET', '/api/v1/reports/daily-financial-summary'), $context)->status);
        self::assertSame(405, $controller->handle(new HttpRequest('POST', '/api/v1/reports/daily-financial-summary?date=2026-12-30'), $context)->status);
    }
}
