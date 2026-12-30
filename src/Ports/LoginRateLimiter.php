<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Ports;

use DateTimeImmutable;

interface LoginRateLimiter
{
    /** Client key must be derived by the trusted host, not supplied by request JSON. */
    public function isAllowed(string $clientKey, string $normalizedEmail, DateTimeImmutable $now): bool;

    public function recordFailure(string $clientKey, string $normalizedEmail, DateTimeImmutable $now): void;

    public function recordSuccess(string $clientKey, string $normalizedEmail, DateTimeImmutable $now): void;

    public function retryAfterSeconds(string $clientKey, string $normalizedEmail, DateTimeImmutable $now): int;
}
