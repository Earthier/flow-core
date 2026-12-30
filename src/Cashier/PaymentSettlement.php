<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Cashier;

use InvalidArgumentException;

final readonly class PaymentSettlement
{
    public function __construct(
        public int $amountAppliedMinor,
        public ?int $tenderedMinor,
        public int $changeMinor,
        public int $cashDrawerEffectMinor,
    ) {
    }

    public static function cash(int $amountDueMinor, int $tenderedMinor): self
    {
        if ($amountDueMinor <= 0 || $tenderedMinor <= 0) {
            throw new InvalidArgumentException('Amounts must be positive integer minor units.');
        }

        if ($tenderedMinor < $amountDueMinor) {
            throw new InvalidArgumentException('Cash tender is insufficient.');
        }

        return new self(
            amountAppliedMinor: $amountDueMinor,
            tenderedMinor: $tenderedMinor,
            changeMinor: $tenderedMinor - $amountDueMinor,
            cashDrawerEffectMinor: $amountDueMinor,
        );
    }

    public static function nonCash(
        int $amountDueMinor,
        int $amountPaidMinor,
        PaymentMethod $method,
    ): self {
        if ($method === PaymentMethod::Cash) {
            throw new InvalidArgumentException('Cash payments must use the cash settlement method.');
        }

        if ($amountDueMinor <= 0 || $amountPaidMinor <= 0) {
            throw new InvalidArgumentException('Amounts must be positive integer minor units.');
        }

        if ($amountPaidMinor > $amountDueMinor) {
            throw new InvalidArgumentException('Non-cash overpayment is not supported.');
        }

        return new self(
            amountAppliedMinor: $amountPaidMinor,
            tenderedMinor: null,
            changeMinor: 0,
            cashDrawerEffectMinor: 0,
        );
    }
}