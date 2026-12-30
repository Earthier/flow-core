<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Adapters\Sqlite;

use BridgeWork\FlowCore\Identity\UserAccount;
use BridgeWork\FlowCore\Ports\UserAccountRepository;
use DateTimeImmutable;
use InvalidArgumentException;
use DateTimeZone;
use PDO;
use RuntimeException;

final class SqliteUserAccountRepository implements UserAccountRepository
{
    public function __construct(private readonly PDO $connection) {}

    public function findByEmail(string $normalizedEmail): ?UserAccount
    {
        $statement = $this->connection->prepare('SELECT id, email, password_hash, active, created_at FROM users WHERE email = :email COLLATE NOCASE');
        $statement->execute(['email' => strtolower(trim($normalizedEmail))]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $this->hydrate($row);
    }

    public function findById(string $userId): ?UserAccount
    {
        $statement = $this->connection->prepare('SELECT id, email, password_hash, active, created_at FROM users WHERE id = :id');
        $statement->execute(['id' => $userId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $this->hydrate($row);
    }

    public function save(UserAccount $user): UserAccount
    {
        $statement = $this->connection->prepare('INSERT INTO users (id, email, password_hash, active, created_at) VALUES (:id, :email, :password_hash, :active, :created_at)');
        $statement->execute(['id' => $user->id, 'email' => $user->email, 'password_hash' => $user->passwordHash, 'active' => $user->active ? 1 : 0, 'created_at' => self::toMicroseconds($user->createdAt)]);
        return $user;
    }

    public function setActive(string $userId, bool $active): bool
    {
        $statement = $this->connection->prepare('UPDATE users SET active = :active WHERE id = :id');
        $statement->execute(['active' => $active ? 1 : 0, 'id' => $userId]);
        return $statement->rowCount() === 1;
    }

    public function updatePasswordHash(string $userId, string $passwordHash): bool
    {
        if (password_get_info($passwordHash)['algo'] === null) {
            throw new InvalidArgumentException('A supported password hash is required.');
        }
        $statement = $this->connection->prepare('UPDATE users SET password_hash = :password_hash WHERE id = :id');
        $statement->execute(['password_hash' => $passwordHash, 'id' => $userId]);
        return $statement->rowCount() === 1;
    }

    private function hydrate(array $row): UserAccount
    {
        return new UserAccount((string) $row['id'], (string) $row['email'], (string) $row['password_hash'], self::fromMicroseconds((int) $row['created_at']), (int) $row['active'] === 1);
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
        if ($dateTime === false) { throw new RuntimeException('Stored user timestamp is invalid.'); }
        return $dateTime;
    }
}
