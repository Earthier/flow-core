<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Catalog;

use BridgeWork\FlowCore\Shared\Money;
use InvalidArgumentException;

/** A business-defined service offering; persistence is provided through repository ports. */
final readonly class ServiceDefinition
{
    public function __construct(
        public string $id,
        public string $name,
        public int $durationSeconds,
        public Money $basePrice,
        public int $bufferSeconds = 0,
        public bool $active = true,
    ) {
        if (trim($id) === '' || trim($name) === '') {
            throw new InvalidArgumentException('Service ID and name are required.');
        }
        if ($durationSeconds <= 0 || $bufferSeconds < 0) {
            throw new InvalidArgumentException('Service duration must be positive and buffer cannot be negative.');
        }
        if ($basePrice->isNegative()) {
            throw new InvalidArgumentException('A service base price cannot be negative.');
        }
        if ($durationSeconds > PHP_INT_MAX - $bufferSeconds) {
            throw new InvalidArgumentException('Service occupied duration exceeds the supported range.');
        }
    }

    public function occupiedDurationSeconds(): int
    {
        return $this->durationSeconds + $this->bufferSeconds;
    }
}
