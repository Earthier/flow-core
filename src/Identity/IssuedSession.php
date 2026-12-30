<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Identity;

final readonly class IssuedSession
{
    public function __construct(
        public string $token,
        public AuthSession $session,
        public UserAccount $user,
    ) {
    }
}
