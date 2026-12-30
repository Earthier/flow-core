<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Ports;

use BridgeWork\FlowCore\Identity\UserAccount;

interface UserAccountRepository
{
    public function findByEmail(string $normalizedEmail): ?UserAccount;

    public function findById(string $userId): ?UserAccount;

    public function save(UserAccount $user): UserAccount;

    public function setActive(string $userId, bool $active): bool;

    public function updatePasswordHash(string $userId, string $passwordHash): bool;
}
