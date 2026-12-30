<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Cashier;

use BridgeWork\FlowCore\Shared\Money;
use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;

final readonly class CashRegisterSession
{
    /** @param list<CashRegisterMovement> $movements */
    private function __construct(
        public string $id,
        public string $registerId,
        public string $openedBy,
        public DateTimeImmutable $openedAt,
        public Money $openingFloat,
        public array $movements,
        public ?CashRegisterCloseout $closeout,
    ) {
    }

    public static function open(
        string $id,
        string $registerId,
        string $openedBy,
        DateTimeImmutable $openedAt,
        Money $openingFloat,
    ): self {
        if (trim($id) === '' || trim($registerId) === '' || trim($openedBy) === '') {
            throw new InvalidArgumentException('Session ID, register ID, and opening actor are required.');
        }
        if ($openingFloat->isNegative()) {
            throw new InvalidArgumentException('Opening float cannot be negative.');
        }

        return new self($id, trim($registerId), trim($openedBy), $openedAt, $openingFloat, [], null);
    }

    public function isOpen(): bool
    {
        return $this->closeout === null;
    }

    public function record(CashRegisterMovement $movement): self
    {
        if (!$this->isOpen()) {
            throw new DomainException('Cannot record a movement in a closed register session.');
        }
        if ($movement->amount->currency !== $this->openingFloat->currency) {
            throw new InvalidArgumentException('Movement currency must match the register currency.');
        }
        foreach ($this->movements as $existing) {
            if ($existing->reference === $movement->reference) {
                throw new DomainException('A movement with this reference already exists in the session.');
            }
        }

        $movements = $this->movements;
        $movements[] = $movement;

        // Validate the new balance now so overflow is caught at the point of recording.
        $this->calculateExpectedBalance($movements);

        return new self($this->id, $this->registerId, $this->openedBy, $this->openedAt, $this->openingFloat, $movements, null);
    }

    public function expectedBalance(): Money
    {
        return $this->calculateExpectedBalance($this->movements);
    }

    public function close(
        Money $countedBalance,
        DateTimeImmutable $closedAt,
        string $closedBy,
    ): self {
        if (!$this->isOpen()) {
            throw new DomainException('Register session is already closed.');
        }
        if ($countedBalance->currency !== $this->openingFloat->currency) {
            throw new InvalidArgumentException('Counted balance currency must match the register currency.');
        }
        if ($closedAt < $this->openedAt) {
            throw new InvalidArgumentException('Register cannot close before it was opened.');
        }

        $closeout = new CashRegisterCloseout(
            $this->expectedBalance(),
            $countedBalance,
            $closedAt,
            $closedBy,
        );

        return new self(
            $this->id,
            $this->registerId,
            $this->openedBy,
            $this->openedAt,
            $this->openingFloat,
            $this->movements,
            $closeout,
        );
    }

    /** @param list<CashRegisterMovement> $movements */
    private function calculateExpectedBalance(array $movements): Money
    {
        $balance = $this->openingFloat;
        foreach ($movements as $movement) {
            $balance = $balance->add($movement->effect());
        }

        return $balance;
    }
}
