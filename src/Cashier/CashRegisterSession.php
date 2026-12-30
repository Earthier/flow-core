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
        public int $version,
    ) {
        if ($version < 1) {
            throw new InvalidArgumentException('Register session version must be positive.');
        }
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

        return new self($id, trim($registerId), trim($openedBy), $openedAt, $openingFloat, [], null, 1);
    }

    /** @param list<CashRegisterMovement> $movements */
    public static function reconstitute(
        string $id,
        string $registerId,
        string $openedBy,
        DateTimeImmutable $openedAt,
        Money $openingFloat,
        array $movements,
        ?CashRegisterCloseout $closeout,
        int $version,
    ): self {
        if (trim($id) === '' || trim($registerId) === '' || trim($openedBy) === '') {
            throw new InvalidArgumentException('Persisted register identifiers cannot be blank.');
        }
        foreach ($movements as $movement) {
            if (!$movement instanceof CashRegisterMovement) {
                throw new InvalidArgumentException('Persisted movements must be cash-register movements.');
            }
            if ($movement->amount->currency !== $openingFloat->currency) {
                throw new InvalidArgumentException('Persisted movement currency must match register currency.');
            }
        }

        $session = new self($id, $registerId, $openedBy, $openedAt, $openingFloat, array_values($movements), $closeout, $version);
        $expected = $session->calculateExpectedBalance($session->movements);
        if ($closeout !== null
            && ($closeout->expectedBalance->currency !== $expected->currency
                || $closeout->expectedBalance->minor !== $expected->minor)) {
            throw new InvalidArgumentException('Persisted closeout does not match the session movement balance.');
        }

        return $session;
    }

    public function withVersion(int $version): self
    {
        return self::reconstitute(
            $this->id,
            $this->registerId,
            $this->openedBy,
            $this->openedAt,
            $this->openingFloat,
            $this->movements,
            $this->closeout,
            $version
        );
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
        if ($movement->occurredAt !== null && $movement->occurredAt < $this->openedAt) {
            throw new InvalidArgumentException('A register movement cannot predate its session.');
        }
        foreach ($this->movements as $existing) {
            if ($existing->reference === $movement->reference) {
                throw new DomainException('A movement with this reference already exists in the session.');
            }
        }

        $movements = $this->movements;
        $movements[] = $movement;
        $this->calculateExpectedBalance($movements);

        return new self($this->id, $this->registerId, $this->openedBy, $this->openedAt, $this->openingFloat, $movements, null, $this->version);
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
            throw new InvalidArgumentException('Counted balance currency must match register currency.');
        }
        if ($closedAt < $this->openedAt) {
            throw new InvalidArgumentException('Register cannot close before it was opened.');
        }

        $closeout = new CashRegisterCloseout($this->expectedBalance(), $countedBalance, $closedAt, $closedBy);

        return new self(
            $this->id,
            $this->registerId,
            $this->openedBy,
            $this->openedAt,
            $this->openingFloat,
            $this->movements,
            $closeout,
            $this->version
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
