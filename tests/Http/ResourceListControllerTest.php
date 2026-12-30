<?php

declare(strict_types=1);

namespace BridgeWork\\FlowCore\\Tests\\Http;

use BridgeWork\\FlowCore\\Application\\ResourceListService;
use BridgeWork\\FlowCore\\Authorization\\CapabilityPolicy;
use BridgeWork\\FlowCore\\Http\\HttpRequest;
use BridgeWork\\FlowCore\\Http\\ResourceListController;
use BridgeWork\\FlowCore\\Identity\\TenantContext;
use BridgeWork\\FlowCore\\Ports\\ResourceListRepository;
use PHPUnit\\Framework\\TestCase;

final class ResourceListControllerTest extends TestCase
{
    public function testListsBookingsWithBoundedPaginationAndStatus(): void
    {
        $repository = $this->createMock(ResourceListRepository::class);
        $repository->expects(self::once())->method('listBookings')
            ->with('tenant-a', 'confirmed', 10, 20)
            ->willReturn(['items' => [['id' => 'booking-a']], 'total' => 31]);
        $controller = new ResourceListController(new ResourceListService(
            $repository, new CapabilityPolicy(['manager' => ['booking.read']])
        ));

        $response = $controller->handle(
            new HttpRequest('GET', '/api/v1/bookings?status=confirmed&limit=10&offset=20'),
            new TenantContext('tenant-a', 'manager-a', 'manager')
        );

        self::assertSame(200, $response->status);
        self::assertStringContainsString('"has_more":true', $response->body);
        self::assertStringContainsString('"total":31', $response->body);
    }

    public function testRejectsInvalidStatusAndUnboundedPagination(): void
    {
        $repository = $this->createMock(ResourceListRepository::class);
        $repository->expects(self::never())->method('listBookings');
        $controller = new ResourceListController(new ResourceListService($repository, new CapabilityPolicy(['manager' => ['booking.read']])));
        $context = new TenantContext('tenant-a', 'manager-a', 'manager');

        self::assertSame(422, $controller->handle(new HttpRequest('GET', '/api/v1/bookings?status=unknown'), $context)->status);
        self::assertSame(422, $controller->handle(new HttpRequest('GET', '/api/v1/bookings?limit=1000'), $context)->status);
    }

    public function testVisitListUsesSeparateCapability(): void
    {
        $repository = $this->createMock(ResourceListRepository::class);
        $repository->expects(self::never())->method('listVisits');
        $controller = new ResourceListController(new ResourceListService($repository, new CapabilityPolicy(['reception' => ['booking.read']])));
        $response = $controller->handle(
            new HttpRequest('GET', '/api/v1/visits'),
            new TenantContext('tenant-a', 'reception-a', 'reception')
        );
        self::assertSame(403, $response->status);
    }
}
