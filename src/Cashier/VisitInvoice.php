<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Cashier;

use BridgeWork\FlowCore\Shared\Money;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Finalized amount due for one visit. Invoice totals are immutable; corrections
 * should be represented by a separate adjustment workflow in the host app.
 */
final readonly class VisitInvoice
{
    public function __construct(
        public string $visitId,
        public Money $amountDue,
        public DateTimeImmutable $issuedAt,
    ) {
        if (trim($visitId) === '') {
            throw new InvalidArgumentException('Visit ID is required for an invoice.');
        }
        if ($amountDue->isNegative() || $amountDue->isZero()) {
            throw new InvalidArgumentException('Invoice amount due must be positive.');
        }
    }
}
