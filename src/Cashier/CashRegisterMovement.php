<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Cashier;

use BridgeWork\FlowCore\Shared\Money;
use DateTimeImmutable;
use InvalidArgumentException;

final readonly class CashRegisterMovement
{
    public function __construct(
        public CashMovementType $type,
        public Money $amount,
        public string $reference,
        public ?DateTimeImmutable $occurredAt = null,
        public ?string $actorId = null,
    ) {
        if (trim($reference) === '') {
            throw new InvalidArgumentException('A movement reference is required.');
        }
        if ($amount->isZero()
            || ($type !== CashMovementType::Adjustment && $amount->isNegative())) {
            throw new InvalidArgumentException('Movement amount must be positive; adjustments may be signed.');
        }
        if ($actorId !== null && trim($actorId) === '') {
            throw new InvalidArgumentException('Movement actor cannot be blank.');
        }
    }

    public function drawerEffect(): Money
    {
        $minor = match ($this->type) {
            CashMovementType::CashSale, CashMovementType::PaidIn => $this->amount->minor,
            CashMovementType::CashRefund, CashMovementType::CashExpense, CashMovementType::PaidOut => -$this->amount->minor,
            CashMovementType::Adjustment => $this->amount->minor,
        };

        return new Money($minor, $this->amount->currency);
    }

    public static function adjustment(
        Money $signedAmount,
        string $reference,
        ?DateTimeImmutable $occurredAt = null,
        ?string $actorId = null,
    ): self {
        if ($signedAmount->isZero() || trim($reference) === '') {
            throw new InvalidArgumentException('Adjustment amount and reference are required.');
        }

        return new self(CashMovementType::Adjustment, $signedAmount, $reference, $occurredAt, $actorId);
    }

    public function effect(): Money
    {
        return $this->drawerEffect();
    }
}
