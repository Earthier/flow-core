<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Tests\Cashier;

use BridgeWork\FlowCore\Cashier\PaymentMethod;
use BridgeWork\FlowCore\Cashier\PaymentSettlement;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class PaymentSettlementTest extends TestCase
{
    public function testCashSettlementCalculatesChangeAndDrawerEffect(): void
    {
        $settlement = PaymentSettlement::cash(1250, 1500);

        self::assertSame(1250, $settlement->amountAppliedMinor);
        self::assertSame(250, $settlement->changeMinor);
        self::assertSame(1250, $settlement->cashDrawerEffectMinor);
    }

    public function testNonCashSettlementDoesNotChangeCashDrawer(): void
    {
        $settlement = PaymentSettlement::nonCash(1250, 800, PaymentMethod::Card);

        self::assertSame(800, $settlement->amountAppliedMinor);
        self::assertSame(0, $settlement->cashDrawerEffectMinor);
    }

    public function testCashCannotBeSettledThroughNonCashMethod(): void
    {
        $this->expectException(InvalidArgumentException::class);
        PaymentSettlement::nonCash(1250, 800, PaymentMethod::Cash);
    }

    public function testInsufficientCashIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        PaymentSettlement::cash(1250, 1000);
    }
}