<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Ports;

use BridgeWork\FlowCore\Identity\AuthSession;

interface AuthSessionRepository
{
    public function findByTokenHash(string $tokenHash): ?AuthSession;

    public function save(AuthSession $session): AuthSession;

    public function revoke(string $sessionId, string $userId, \DateTimeImmutable $revokedAt): bool;
}
