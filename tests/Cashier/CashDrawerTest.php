<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Tests\Cashier;

use BridgeWork\FlowCore\Cashier\CashDrawer;
use PHPUnit\Framework\TestCase;

final class CashDrawerTest extends TestCase
{
    public function testExpectedBalanceIncludesAllCashMovements(): void
    {
        $drawer = new CashDrawer();

        self::assertSame(
            10750,
            $drawer->expectedBalance(5000, 8000, 1000, 500, 250, 1000)
        );
    }

    public function testVarianceCanBePositiveOrNegative(): void
    {
        $drawer = new CashDrawer();

        self::assertSame(200, $drawer->variance(1200, 1000));
        self::assertSame(-200, $drawer->variance(800, 1000));
    }
}