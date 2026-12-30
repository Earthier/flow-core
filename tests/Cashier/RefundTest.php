<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Tests\Cashier;

use BridgeWork\FlowCore\Cashier\Refund;
use BridgeWork\FlowCore\Shared\Money;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class RefundTest extends TestCase
{
    public function testAllowsPartialRefundWithinCapturedBalance(): void
    {
        $refund = new Refund('refund-1', 'payment-1', new Money(300, 'EGP'), new DateTimeImmutable(), 'Customer request');
        $refund->assertWithinRemainingCapturedAmount(new Money(1000, 'EGP'), new Money(500, 'EGP'));
        self::assertSame(300, $refund->amount->minor);
    }

    public function testRejectsRefundAboveRemainingCapturedBalance(): void
    {
        $refund = new Refund('refund-1', 'payment-1', new Money(600, 'EGP'), new DateTimeImmutable(), 'Customer request');
        $this->expectException(InvalidArgumentException::class);
        $refund->assertWithinRemainingCapturedAmount(new Money(1000, 'EGP'), new Money(500, 'EGP'));
    }
}
