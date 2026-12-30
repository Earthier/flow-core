<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Application;

use BridgeWork\FlowCore\Identity\AuthSession;
use BridgeWork\FlowCore\Identity\IssuedSession;
use BridgeWork\FlowCore\Identity\TenantContext;
use BridgeWork\FlowCore\Ports\AuthSessionRepository;
use BridgeWork\FlowCore\Ports\TenantMembershipRepository;
use BridgeWork\FlowCore\Ports\TransactionManager;
use BridgeWork\FlowCore\Ports\UserAccountRepository;
use DateInterval;
use DateTimeImmutable;
use DomainException;

final class AuthenticationService
{
    private string $dummyPasswordHash;

    public function __construct(
        private readonly UserAccountRepository $users,
        private readonly AuthSessionRepository $sessions,
        private readonly TenantMembershipRepository $memberships,
        private readonly TransactionManager $transactions,
    ) {
        $dummy = bin2hex(random_bytes(32));
        $hash = password_hash($dummy, PASSWORD_DEFAULT);
        if (!is_string($hash)) {
            throw new DomainException('Password hashing is unavailable.');
        }
        $this->dummyPasswordHash = $hash;
    }

    /**
     * Returns a raw random token once. Only its SHA-256 hash is persisted.
     * The HTTP host must rate-limit login attempts and set secure cookie policy.
     */
    public function authenticate(
        string $email,
        string $password,
        DateTimeImmutable $now,
        int $ttlSeconds = 3600,
    ): ?IssuedSession {
        if ($ttlSeconds < 300 || $ttlSeconds > 2_592_000) {
            throw new DomainException('Session lifetime must be between five minutes and thirty days.');
        }

        $normalizedEmail = strtolower(trim($email));
        $validEmail = filter_var($normalizedEmail, FILTER_VALIDATE_EMAIL) !== false;
        $user = $validEmail ? $this->users->findByEmail($normalizedEmail) : null;
        $hash = $user?->passwordHash ?? $this->dummyPasswordHash;
        $passwordMatches = password_verify($password, $hash);

        if (!$validEmail || $user === null || !$user->active || !$passwordMatches) {
            return null;
        }

        $token = bin2hex(random_bytes(32));
        $session = new AuthSession(
            bin2hex(random_bytes(16)),
            $user->id,
            hash('sha256', $token),
            $now,
            $now->add(new DateInterval('PT' . $ttlSeconds . 'S')),
        );

        $this->transactions->run(fn (): AuthSession => $this->sessions->save($session));

        return new IssuedSession($token, $session, $user);
    }

    public function resolveTenantContext(
        string $rawToken,
        string $tenantId,
        DateTimeImmutable $now,
    ): ?TenantContext {
        if (!preg_match('/\A[a-f0-9]{64}\z/', $rawToken) || trim($tenantId) === '') {
            return null;
        }

        $session = $this->sessions->findByTokenHash(hash('sha256', $rawToken));
        if ($session === null || !$session->isUsableAt($now)) {
            return null;
        }

        $user = $this->users->findById($session->userId);
        if ($user === null || !$user->active) {
            return null;
        }

        $membership = $this->memberships->findForUserAndTenant($user->id, $tenantId);
        if ($membership === null || !$membership->active) {
            return null;
        }

        return new TenantContext($membership->tenantId, $user->id, $membership->role);
    }

    public function revoke(string $rawToken, DateTimeImmutable $now): bool
    {
        if (!preg_match('/\A[a-f0-9]{64}\z/', $rawToken)) {
            return false;
        }
        $session = $this->sessions->findByTokenHash(hash('sha256', $rawToken));
        if ($session === null || !$session->isUsableAt($now)) {
            return false;
        }

        return $this->sessions->revoke($session->id, $session->userId, $now);
    }
}
