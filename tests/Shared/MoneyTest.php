<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Tests\Shared;

use BridgeWork\FlowCore\Shared\Money;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\TestCase;

final class MoneyTest extends TestCase
{
    public function testAdditionAndSubtractionPreserveCurrency(): void
    {
        $total = (new Money(1250, 'USD'))->add(new Money(250, 'USD'));
        self::assertSame(1500, $total->minor);
        self::assertSame(1000, $total->subtract(new Money(500, 'USD'))->minor);
    }

    public function testDifferentCurrenciesCannotBeCombined(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new Money(100, 'USD'))->add(new Money(100, 'EUR'));
    }

    public function testInvalidCurrencyCodeIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Money(100, 'usd');
    }

    public function testAdditionOverflowIsRejected(): void
    {
        $this->expectException(LogicException::class);
        (new Money(PHP_INT_MAX, 'USD'))->add(new Money(1, 'USD'));
    }

    public function testNegativeMoneyCanRepresentRefundEffects(): void
    {
        $refund = new Money(-250, 'USD');

        self::assertTrue($refund->isNegative());
        self::assertFalse($refund->isZero());
    }
}