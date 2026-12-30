<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Adapters\Sqlite;

use BridgeWork\FlowCore\Ports\LoginRateLimiter;
use DateTimeImmutable;
use DomainException;
use PDO;

final class SqliteLoginRateLimiter implements LoginRateLimiter
{
    public function __construct(
        private readonly PDO $connection,
        private readonly int $maxAttempts = 5,
        private readonly int $windowSeconds = 900,
        private readonly int $blockSeconds = 900,
    ) {
        if ($maxAttempts < 1 || $windowSeconds < 1 || $blockSeconds < 1) {
            throw new DomainException('Login rate-limit settings must be positive.');
        }
    }

    public function isAllowed(string $clientKey, string $normalizedEmail, DateTimeImmutable $now): bool
    {
        $statement = $this->connection->prepare('SELECT blocked_until FROM login_rate_limits WHERE key_hash = :key_hash');
        $statement->execute(['key_hash' => self::keyHash($clientKey, $normalizedEmail)]);
        $blockedUntil = $statement->fetchColumn();
        return $blockedUntil === false || $blockedUntil === null || (int) $blockedUntil <= self::toMicroseconds($now);
    }

    public function recordFailure(string $clientKey, string $normalizedEmail, DateTimeImmutable $now): void
    {
        $nowValue = self::toMicroseconds($now);
        $windowMicros = $this->windowSeconds * 1_000_000;
        $blockMicros = $this->blockSeconds * 1_000_000;
        $statement = $this->connection->prepare(
            'INSERT INTO login_rate_limits (key_hash, failures, window_started_at, blocked_until, updated_at)
             VALUES (:key_hash, 1, :window_started_at, NULL, :updated_at)
             ON CONFLICT (key_hash) DO UPDATE SET
                failures = CASE
                    WHEN excluded.updated_at - login_rate_limits.window_started_at >= :window_reset
                    THEN 1 ELSE login_rate_limits.failures + 1 END,
                window_started_at = CASE
                    WHEN excluded.updated_at - login_rate_limits.window_started_at >= :window_start_reset
                    THEN excluded.updated_at ELSE login_rate_limits.window_started_at END,
                blocked_until = CASE
                    WHEN (CASE
                        WHEN excluded.updated_at - login_rate_limits.window_started_at >= :window_count_reset
                        THEN 1 ELSE login_rate_limits.failures + 1 END) >= :max_attempts
                    THEN excluded.updated_at + :block_duration ELSE NULL END,
                updated_at = excluded.updated_at'
        );
        $statement->bindValue(':key_hash', self::keyHash($clientKey, $normalizedEmail), PDO::PARAM_STR);
        $statement->bindValue(':window_started_at', $nowValue, PDO::PARAM_INT);
        $statement->bindValue(':updated_at', $nowValue, PDO::PARAM_INT);
        $statement->bindValue(':window_reset', $windowMicros, PDO::PARAM_INT);
        $statement->bindValue(':window_start_reset', $windowMicros, PDO::PARAM_INT);
        $statement->bindValue(':window_count_reset', $windowMicros, PDO::PARAM_INT);
        $statement->bindValue(':max_attempts', $this->maxAttempts, PDO::PARAM_INT);
        $statement->bindValue(':block_duration', $blockMicros, PDO::PARAM_INT);
        $statement->execute();
    }

    public function recordSuccess(string $clientKey, string $normalizedEmail, DateTimeImmutable $now): void
    {
        $statement = $this->connection->prepare('DELETE FROM login_rate_limits WHERE key_hash = :key_hash');
        $statement->execute(['key_hash' => self::keyHash($clientKey, $normalizedEmail)]);
    }

    public function retryAfterSeconds(string $clientKey, string $normalizedEmail, DateTimeImmutable $now): int
    {
        $statement = $this->connection->prepare('SELECT blocked_until FROM login_rate_limits WHERE key_hash = :key_hash');
        $statement->execute(['key_hash' => self::keyHash($clientKey, $normalizedEmail)]);
        $blockedUntil = $statement->fetchColumn();
        if ($blockedUntil === false || $blockedUntil === null) {
            return 0;
        }

        $remaining = (int) $blockedUntil - self::toMicroseconds($now);
        return $remaining <= 0 ? 0 : (int) ceil($remaining / 1_000_000);
    }

    private static function keyHash(string $clientKey, string $normalizedEmail): string
    {
        $clientKey = trim($clientKey);
        $normalizedEmail = strtolower(trim($normalizedEmail));
        if ($clientKey === '' || $normalizedEmail === '') {
            throw new DomainException('Trusted client key and normalized email are required for login throttling.');
        }

        return hash('sha256', $clientKey . "\0" . $normalizedEmail);
    }

    private static function toMicroseconds(DateTimeImmutable $dateTime): int
    {
        return $dateTime->getTimestamp() * 1_000_000 + (int) $dateTime->format('u');
    }
}
