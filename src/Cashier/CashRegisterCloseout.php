<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Cashier;

use BridgeWork\FlowCore\Shared\Money;
use DateTimeImmutable;
use InvalidArgumentException;

final readonly class CashRegisterCloseout
{
    public Money $variance;

    public function __construct(
        public Money $expectedBalance,
        public Money $countedBalance,
        public DateTimeImmutable $closedAt,
        public string $closedBy,
    ) {
        if ($countedBalance->isNegative()) {
            throw new InvalidArgumentException('Counted cash cannot be negative.');
        }
        if (trim($closedBy) === '') {
            throw new InvalidArgumentException('The closing actor is required.');
        }

        $this->variance = $countedBalance->subtract($expectedBalance);
    }
}
