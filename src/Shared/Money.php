<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Shared;

use InvalidArgumentException;
use LogicException;

/**
 * Currency-safe money value stored as integer minor units.
 *
 * Examples: USD 10.25 = 1025; JPY 10 = 10.
 * The caller is responsible for supplying the correct minor-unit exponent
 * for the currency. This class deliberately does not infer currency rules.
 */
final readonly class Money
{
    public function __construct(
        public int $minor,
        public string $currency,
    ) {
        if (!preg_match('/^[A-Z]{3}$/', $currency)) {
            throw new InvalidArgumentException('Currency must be a three-letter uppercase code.');
        }
    }

    public function add(self $other): self
    {
        $this->assertSameCurrency($other);

        if (($other->minor > 0 && $this->minor > PHP_INT_MAX - $other->minor)
            || ($other->minor < 0 && $this->minor < PHP_INT_MIN - $other->minor)) {
            throw new LogicException('Money addition overflow.');
        }

        return new self($this->minor + $other->minor, $this->currency);
    }

    public function subtract(self $other): self
    {
        $this->assertSameCurrency($other);

        if (($other->minor > 0 && $this->minor < PHP_INT_MIN + $other->minor)
            || ($other->minor < 0 && $this->minor > PHP_INT_MAX + $other->minor)) {
            throw new LogicException('Money subtraction overflow.');
        }

        return new self($this->minor - $other->minor, $this->currency);
    }

    public function isNegative(): bool
    {
        return $this->minor < 0;
    }

    public function isZero(): bool
    {
        return $this->minor === 0;
    }

    private function assertSameCurrency(self $other): void
    {
        if ($this->currency !== $other->currency) {
            throw new InvalidArgumentException('Cannot combine different currencies.');
        }
    }
}