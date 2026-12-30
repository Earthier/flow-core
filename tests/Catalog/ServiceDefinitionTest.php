<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Tests\Catalog;

use BridgeWork\FlowCore\Catalog\ServiceDefinition;
use BridgeWork\FlowCore\Shared\Money;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ServiceDefinitionTest extends TestCase
{
    public function testOccupiedDurationIncludesBuffer(): void
    {
        $service = new ServiceDefinition('svc-1', 'Consultation', 1800, new Money(2500, 'USD'), 300);
        self::assertSame(2100, $service->occupiedDurationSeconds());
    }

    public function testNegativePriceIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ServiceDefinition('svc-1', 'Consultation', 1800, new Money(-1, 'USD'));
    }
}
