<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Identity;

use DateTimeImmutable;
use InvalidArgumentException;

final readonly class AuthSession
{
    public function __construct(
        public string $id,
        public string $userId,
        public string $tokenHash,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $expiresAt,
        public ?DateTimeImmutable $revokedAt = null,
    ) {
        if (trim($id) === '' || trim($userId) === '' || !preg_match('/\A[a-f0-9]{64}\z/', $tokenHash)) {
            throw new InvalidArgumentException('Session IDs and a SHA-256 token hash are required.');
        }
        if ($expiresAt <= $createdAt || ($revokedAt !== null && $revokedAt < $createdAt)) {
            throw new InvalidArgumentException('Session timestamps are invalid.');
        }
    }

    public function isUsableAt(DateTimeImmutable $now): bool
    {
        return $this->revokedAt === null && $now < $this->expiresAt;
    }
}
