<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Adapters\Sqlite;

use BridgeWork\FlowCore\Identity\AuthSession;
use BridgeWork\FlowCore\Ports\AuthSessionRepository;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RuntimeException;

final class SqliteAuthSessionRepository implements AuthSessionRepository
{
    public function __construct(private readonly PDO $connection) {}

    public function findByTokenHash(string $tokenHash): ?AuthSession
    {
        $statement = $this->connection->prepare('SELECT id, user_id, token_hash, created_at, expires_at, revoked_at FROM auth_sessions WHERE token_hash = :token_hash');
        $statement->execute(['token_hash' => $tokenHash]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : new AuthSession(
            (string) $row['id'], (string) $row['user_id'], (string) $row['token_hash'],
            self::fromMicroseconds((int) $row['created_at']), self::fromMicroseconds((int) $row['expires_at']),
            $row['revoked_at'] === null ? null : self::fromMicroseconds((int) $row['revoked_at'])
        );
    }

    public function save(AuthSession $session): AuthSession
    {
        $statement = $this->connection->prepare('INSERT INTO auth_sessions (id, user_id, token_hash, created_at, expires_at, revoked_at) VALUES (:id, :user_id, :token_hash, :created_at, :expires_at, NULL)');
        $statement->execute(['id' => $session->id, 'user_id' => $session->userId, 'token_hash' => $session->tokenHash, 'created_at' => self::toMicroseconds($session->createdAt), 'expires_at' => self::toMicroseconds($session->expiresAt)]);
        return $session;
    }

    public function revoke(string $sessionId, string $userId, DateTimeImmutable $revokedAt): bool
    {
        $statement = $this->connection->prepare('UPDATE auth_sessions SET revoked_at = :revoked_at WHERE id = :id AND user_id = :user_id AND revoked_at IS NULL');
        $statement->execute(['revoked_at' => self::toMicroseconds($revokedAt), 'id' => $sessionId, 'user_id' => $userId]);
        return $statement->rowCount() === 1;
    }

    private static function toMicroseconds(DateTimeImmutable $dateTime): int
    {
        return $dateTime->getTimestamp() * 1_000_000 + (int) $dateTime->format('u');
    }

    private static function fromMicroseconds(int $value): DateTimeImmutable
    {
        $seconds = intdiv($value, 1_000_000); $microseconds = $value % 1_000_000;
        if ($microseconds < 0) { --$seconds; $microseconds += 1_000_000; }
        $dateTime = DateTimeImmutable::createFromFormat('U.u', sprintf('%d.%06d', $seconds, $microseconds), new DateTimeZone('UTC'));
        if ($dateTime === false) { throw new RuntimeException('Stored session timestamp is invalid.'); }
        return $dateTime;
    }
}
