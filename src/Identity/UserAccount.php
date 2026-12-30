<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Identity;

use DateTimeImmutable;
use InvalidArgumentException;

final readonly class UserAccount
{
    public string $email;

    public function __construct(
        public string $id,
        string $email,
        public string $passwordHash,
        public DateTimeImmutable $createdAt,
        public bool $active = true,
    ) {
        $email = strtolower(trim($email));
        if (trim($id) === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('A valid user ID and email address are required.');
        }
        if ($passwordHash === '' || password_get_info($passwordHash)['algo'] === null) {
            throw new InvalidArgumentException('A supported password hash is required.');
        }
        $this->email = $email;
    }
}
