<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Shared;

use InvalidArgumentException;

final readonly class IdempotencyKey
{
    private function __construct(public string $value)
    {
    }

    public static function fromString(string $value): self
    {
        $value = trim($value);

        if ($value === '' || strlen($value) > 120 || !preg_match('/\A[A-Za-z0-9:_\-.]+\z/', $value)) {
            throw new InvalidArgumentException('Invalid idempotency key.');
        }

        return new self($value);
    }
}