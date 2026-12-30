<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Cashier;

use InvalidArgumentException;
use LogicException;

final class CashDrawer
{
    /**
     * All values are integer minor units and must be non-negative.
     * Refunds and cash expenses are supplied as positive magnitudes and subtracted.
     */
    public function expectedBalance(
        int $openingFloatMinor,
        int $cashSalesMinor,
        int $cashRefundsMinor,
        int $cashExpensesMinor,
        int $paidInMinor = 0,
        int $paidOutMinor = 0,
        int $adjustmentMinor = 0,
    ): int {
        foreach ([
            $openingFloatMinor,
            $cashSalesMinor,
            $cashRefundsMinor,
            $cashExpensesMinor,
            $paidInMinor,
            $paidOutMinor,
        ] as $amount) {
            if ($amount < 0) {
                throw new InvalidArgumentException('Drawer components must be non-negative.');
            }
        }

        $balance = $this->safeAdd($openingFloatMinor, $cashSalesMinor);
        $balance = $this->safeAdd($balance, -$cashRefundsMinor);
        $balance = $this->safeAdd($balance, -$cashExpensesMinor);
        $balance = $this->safeAdd($balance, $paidInMinor);
        $balance = $this->safeAdd($balance, -$paidOutMinor);

        return $this->safeAdd($balance, $adjustmentMinor);
    }

    public function variance(int $countedMinor, int $expectedMinor): int
    {
        if ($countedMinor < 0) {
            throw new InvalidArgumentException('Counted cash cannot be negative.');
        }

        if ($expectedMinor < 0 && $countedMinor > PHP_INT_MAX + $expectedMinor) {
            throw new LogicException('Cash variance overflow.');
        }

        return $countedMinor - $expectedMinor;
    }

    private function safeAdd(int $left, int $right): int
    {
        if (($right > 0 && $left > PHP_INT_MAX - $right)
            || ($right < 0 && $left < PHP_INT_MIN - $right)) {
            throw new LogicException('Cash drawer balance overflow.');
        }

        return $left + $right;
    }
}