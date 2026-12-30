<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Cashier;

use BridgeWork\FlowCore\Shared\Money;
use DateTimeImmutable;
use InvalidArgumentException;

final readonly class Refund
{
    public function __construct(
        public string $id,
        public string $originalPaymentReference,
        public Money $amount,
        public DateTimeImmutable $refundedAt,
        public string $reason,
    ) {
        if (trim($id) === '' || trim($originalPaymentReference) === '' || trim($reason) === '') {
            throw new InvalidArgumentException('Refund ID, original payment reference, and reason are required.');
        }
        if ($amount->isNegative() || $amount->isZero()) {
            throw new InvalidArgumentException('Refund amount must be positive.');
        }
    }

    public function assertWithinRemainingCapturedAmount(Money $captured, Money $alreadyRefunded): void
    {
        if ($captured->currency !== $this->amount->currency
            || $alreadyRefunded->currency !== $this->amount->currency) {
            throw new InvalidArgumentException('Refund and payment currencies must match.');
        }
        if ($captured->isNegative() || $alreadyRefunded->isNegative()) {
            throw new InvalidArgumentException('Captured and refunded totals cannot be negative.');
        }

        $remaining = $captured->subtract($alreadyRefunded);
        if ($remaining->isNegative() || $this->amount->minor > $remaining->minor) {
            throw new InvalidArgumentException('Refund exceeds the remaining captured amount.');
        }
    }
}
