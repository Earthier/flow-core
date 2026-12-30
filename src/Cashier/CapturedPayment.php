<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Cashier;

use BridgeWork\FlowCore\Shared\Money;
use DateTimeImmutable;
use InvalidArgumentException;

final readonly class CapturedPayment
{
    public function __construct(
        public string $id,
        public string $visitId,
        public string $reference,
        public Money $amount,
        public PaymentMethod $method,
        public DateTimeImmutable $capturedAt,
        public string $actorId,
        public ?int $tenderedMinor = null,
        public int $changeMinor = 0,
    ) {
        if (trim($id) === '' || trim($visitId) === '' || trim($reference) === '' || trim($actorId) === '') {
            throw new InvalidArgumentException('Payment, visit, reference, and actor identifiers are required.');
        }
        if ($amount->isNegative() || $amount->isZero()) {
            throw new InvalidArgumentException('Captured payment amount must be positive.');
        }
        if ($method === PaymentMethod::Cash) {
            if ($tenderedMinor === null || $tenderedMinor < $amount->minor
                || $changeMinor !== $tenderedMinor - $amount->minor) {
                throw new InvalidArgumentException('Cash payment tender and change do not match the applied amount.');
            }
        } elseif ($tenderedMinor !== null || $changeMinor !== 0) {
            throw new InvalidArgumentException('Non-cash payment cannot include cash tender or change.');
        }
    }
}
