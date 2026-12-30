<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Tests\Application;

use BridgeWork\FlowCore\Adapters\Pdo\PdoTransactionManager;
use BridgeWork\FlowCore\Adapters\Sqlite\SqliteAuthSessionRepository;
use BridgeWork\FlowCore\Adapters\Sqlite\SqliteTenantMembershipRepository;
use BridgeWork\FlowCore\Adapters\Sqlite\SqliteUserAccountRepository;
use BridgeWork\FlowCore\Application\AuthenticationService;
use BridgeWork\FlowCore\Identity\TenantMembership;
use BridgeWork\FlowCore\Identity\UserAccount;
use DateTimeImmutable;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class AuthenticationServiceTest extends TestCase
{
    private PDO $database;
    private SqliteUserAccountRepository $users;
    private SqliteTenantMembershipRepository $memberships;
    private SqliteAuthSessionRepository $sessions;
    private AuthenticationService $authentication;
    private DateTimeImmutable $now;

    protected function setUp(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('PDO SQLite driver is not installed.');
        }

        $this->database = new PDO('sqlite::memory:');
        $this->database->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->database->exec('PRAGMA foreign_keys = ON');
        $paths = glob(dirname(__DIR__, 2) . '/adapters/sqlite/migrations/*.sql') ?: [];
        sort($paths, SORT_STRING);
        if ($paths === []) {
            throw new RuntimeException('SQLite migrations were not found.');
        }
        foreach ($paths as $path) {
            $sql = file_get_contents($path);
            if ($sql === false) {
                throw new RuntimeException('Could not read migration ' . basename($path));
            }
            $this->database->exec($sql);
        }
        $this->database->exec("INSERT INTO tenants (id, created_at) VALUES ('tenant-a', 1), ('tenant-b', 1)");

        $this->users = new SqliteUserAccountRepository($this->database);
        $this->memberships = new SqliteTenantMembershipRepository($this->database);
        $this->sessions = new SqliteAuthSessionRepository($this->database);
        $transactions = new PdoTransactionManager($this->database);
        $this->authentication = new AuthenticationService($this->users, $this->sessions, $this->memberships, $transactions);
        $this->now = new DateTimeImmutable('2026-12-30T10:00:00Z');

        $hash = password_hash('correct horse battery staple', PASSWORD_DEFAULT);
        if (!is_string($hash)) {
            throw new RuntimeException('Could not hash test password.');
        }
        $this->users->save(new UserAccount('user-a', 'Owner@Example.com', $hash, $this->now));
        $this->memberships->save(new TenantMembership('tenant-a', 'user-a', 'owner'));
    }

    public function testAuthenticatesAndPersistsOnlySessionTokenHash(): void
    {
        $issued = $this->authentication->authenticate('owner@example.com', 'correct horse battery staple', $this->now);
        self::assertNotNull($issued);
        self::assertSame(64, strlen($issued->token));
        self::assertNotSame($issued->token, $issued->session->tokenHash);
        self::assertSame(hash('sha256', $issued->token), $issued->session->tokenHash);
        self::assertSame($issued->session->tokenHash, $this->database->query('SELECT token_hash FROM auth_sessions')->fetchColumn());
        self::assertNotSame($issued->token, $this->database->query('SELECT token_hash FROM auth_sessions')->fetchColumn());
    }

    public function testRejectsInvalidCredentialsAndInactiveUsers(): void
    {
        self::assertNull($this->authentication->authenticate('owner@example.com', 'wrong password', $this->now));
        self::assertNull($this->authentication->authenticate('missing@example.com', 'wrong password', $this->now));
        self::assertNull($this->authentication->authenticate('not-an-email', 'wrong password', $this->now));

        self::assertTrue($this->users->setActive('user-a', false));
        self::assertNull($this->authentication->authenticate('owner@example.com', 'correct horse battery staple', $this->now));
    }

    public function testTenantContextRequiresActiveMembershipAndValidSession(): void
    {
        $issued = $this->authentication->authenticate('owner@example.com', 'correct horse battery staple', $this->now);
        self::assertNotNull($issued);

        $context = $this->authentication->resolveTenantContext($issued->token, 'tenant-a', $this->now);
        self::assertNotNull($context);
        self::assertSame('user-a', $context->userId);
        self::assertSame('tenant-a', $context->tenantId);
        self::assertSame('owner', $context->role);
        self::assertNull($this->authentication->resolveTenantContext($issued->token, 'tenant-b', $this->now));

        $this->memberships->save(new TenantMembership('tenant-a', 'user-a', 'owner', false));
        self::assertNull($this->authentication->resolveTenantContext($issued->token, 'tenant-a', $this->now));
    }

    public function testExpiredAndRevokedSessionsCannotResolveTenantContext(): void
    {
        $issued = $this->authentication->authenticate('owner@example.com', 'correct horse battery staple', $this->now, 300);
        self::assertNotNull($issued);
        self::assertNull($this->authentication->resolveTenantContext($issued->token, 'tenant-a', $this->now->modify('+5 minutes')));
        self::assertTrue($this->authentication->revoke($issued->token, $this->now->modify('+1 minute')));
        self::assertNull($this->authentication->resolveTenantContext($issued->token, 'tenant-a', $this->now->modify('+2 minutes')));
        self::assertFalse($this->authentication->revoke($issued->token, $this->now->modify('+2 minutes')));
    }


    public function testPasswordHashCanBeRotatedWithoutStoringPlaintext(): void
    {
        $newHash = password_hash('new secure password', PASSWORD_DEFAULT);
        self::assertIsString($newHash);
        self::assertTrue($this->users->updatePasswordHash('user-a', $newHash));
        self::assertNull($this->authentication->authenticate('owner@example.com', 'correct horse battery staple', $this->now));
        self::assertNotNull($this->authentication->authenticate('owner@example.com', 'new secure password', $this->now));
        self::assertSame($newHash, $this->database->query("SELECT password_hash FROM users WHERE id = 'user-a'")->fetchColumn());
    }

    public function testSessionCannotBeRevokedByUpdatingItsTokenOrExpiry(): void
    {
        $issued = $this->authentication->authenticate('owner@example.com', 'correct horse battery staple', $this->now);
        self::assertNotNull($issued);
        $this->expectException(\PDOException::class);
        $this->database->exec("UPDATE auth_sessions SET expires_at = expires_at + 100 WHERE id = '" . $issued->session->id . "'");
    }

    public function testSessionLifetimeIsBounded(): void
    {
        $this->expectException(\DomainException::class);
        $this->authentication->authenticate('owner@example.com', 'correct horse battery staple', $this->now, 60);
    }
}
