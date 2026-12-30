<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Tests\Authorization;

use BridgeWork\FlowCore\Authorization\CapabilityPolicy;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class CapabilityPolicyTest extends TestCase
{
    public function testConfiguredCapabilityIsAllowed(): void
    {
        $policy = new CapabilityPolicy(['cashier' => ['payment.record']]);

        self::assertTrue($policy->allows('cashier', 'payment.record'));
    }

    public function testUnknownRoleAndCapabilityAreDenied(): void
    {
        $policy = new CapabilityPolicy(['cashier' => ['payment.record']]);

        self::assertFalse($policy->allows('unknown', 'payment.record'));
        self::assertFalse($policy->allows('cashier', 'payment.refund'));
    }

    public function testInvalidCapabilityConfigurationIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new CapabilityPolicy(['cashier' => 'payment.record']);
    }

}
