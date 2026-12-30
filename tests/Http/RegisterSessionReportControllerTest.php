<?php

declare(strict_types=1);

namespace BridgeWork\\FlowCore\\Tests\\Http;

use BridgeWork\\FlowCore\\Application\\RegisterSessionReportService;
use BridgeWork\\FlowCore\\Authorization\\CapabilityPolicy;
use BridgeWork\\FlowCore\\Http\\HttpRequest;
use BridgeWork\\FlowCore\\Http\\RegisterSessionReportController;
use BridgeWork\\FlowCore\\Identity\\TenantContext;
use BridgeWork\\FlowCore\\Ports\\RegisterSessionReportRepository;
use PHPUnit\\Framework\\TestCase;

final class RegisterSessionReportControllerTest extends TestCase
{
    public function testReturnsTenantScopedShiftSummaryAndPagination(): void
    {
        $reports = $this->createMock(RegisterSessionReportRepository::class);
        $reports->expects(self::once())->method('sessionSummary')
            ->with('tenant-a', 1798588800000000, 1798675200000000, 25, 0)
            ->willReturn(['total' => 1, 'items' => [[
                'id' => 'session-a', 'currency' => 'EGP', 'opening_float_minor' => 10000,
                'expected_balance_minor' => 15000, 'counted_balance_minor' => 14800,
                'variance_minor' => -200, 'movement_count' => 2,
                'movement_breakdown' => [['type' => 'cash_sale', 'count' => 1, 'amount_minor' => 6000, 'drawer_effect_minor' => 6000]],
            ]]]);
        $controller = new RegisterSessionReportController(new RegisterSessionReportService(
            $reports, new CapabilityPolicy(['manager' => ['report.read']])
        ));
        $response = $controller->handle(
            new HttpRequest('GET', '/api/v1/reports/register-sessions?from=2026-12-30T00:00:00Z&to=2026-12-31T00:00:00Z'),
            new TenantContext('tenant-a', 'manager-a', 'manager')
        );
        self::assertSame(200, $response->status);
        self::assertStringContainsString('"variance_minor":-200', $response->body);
        self::assertStringContainsString('"has_more":false', $response->body);
    }

    public function testDeniesMissingReportCapabilityAndRejectsInvalidPagination(): void
    {
        $reports = $this->createMock(RegisterSessionReportRepository::class);
        $reports->expects(self::never())->method('sessionSummary');
        $controller = new RegisterSessionReportController(new RegisterSessionReportService(
            $reports, new CapabilityPolicy(['manager' => ['report.read']])
        ));
        $deniedContext = new TenantContext('tenant-a', 'cashier-a', 'cashier');
        self::assertSame(403, $controller->handle(
            new HttpRequest('GET', '/api/v1/reports/register-sessions?from=2026-12-30T00:00:00Z&to=2026-12-31T00:00:00Z'), $deniedContext
        )->status);

        $authorizedContext = new TenantContext('tenant-a', 'manager-a', 'manager');
        self::assertSame(422, $controller->handle(
            new HttpRequest('GET', '/api/v1/reports/register-sessions?from=2026-12-30T00:00:00Z&to=2026-12-31T00:00:00Z&limit=101'), $authorizedContext
        )->status);
    }
}
