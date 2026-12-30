<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Tests\Http;

use BridgeWork\FlowCore\Adapters\Pdo\PdoTransactionManager;
use BridgeWork\FlowCore\Adapters\Sqlite\SqliteAuthSessionRepository;
use BridgeWork\FlowCore\Adapters\Sqlite\SqliteTenantMembershipRepository;
use BridgeWork\FlowCore\Adapters\Sqlite\SqliteUserAccountRepository;
use BridgeWork\FlowCore\Application\AuthenticationService;
use BridgeWork\FlowCore\Http\AuthenticationController;
use BridgeWork\FlowCore\Http\HttpRequest;
use BridgeWork\FlowCore\Identity\TenantMembership;
use BridgeWork\FlowCore\Identity\UserAccount;
use BridgeWork\FlowCore\Ports\LoginRateLimiter;
use DateTimeImmutable;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class AuthenticationControllerTest extends TestCase
{
    private PDO $database;
    private AuthenticationController $controller;
    private TestLoginRateLimiter $limiter;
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
        foreach ($paths as $path) {
            $sql = file_get_contents($path);
            if ($sql === false) {
                throw new RuntimeException('Could not read migration ' . basename($path));
            }
            $this->database->exec($sql);
        }
        $this->database->exec("INSERT INTO tenants (id, created_at) VALUES ('tenant-a', 1)");
        $now = new DateTimeImmutable('2026-12-30T10:00:00Z');
        $users = new SqliteUserAccountRepository($this->database);
        $users->save(new UserAccount('user-a', 'owner@example.com', password_hash('secure password', PASSWORD_DEFAULT), $now));
        (new SqliteTenantMembershipRepository($this->database))->save(new TenantMembership('tenant-a', 'user-a', 'owner'));

        $authentication = new AuthenticationService(
            $users,
            new SqliteAuthSessionRepository($this->database),
            new SqliteTenantMembershipRepository($this->database),
            new PdoTransactionManager($this->database)
        );
        $this->limiter = new TestLoginRateLimiter();
        $this->controller = new AuthenticationController($authentication, $this->limiter);
        $this->now = $now;
    }

    public function testLoginReturnsNoStoreBearerTokenAndContextCanBeResolved(): void
    {
        $response = $this->controller->handle(new HttpRequest(
            'POST',
            '/api/v1/auth/login',
            ['Content-Type' => 'application/json'],
            '{"email":"owner@example.com","password":"secure password"}',
            'trusted-client-key'
        ), $this->now);

        self::assertSame(200, $response->status);
        self::assertSame('no-store', $response->headers['Cache-Control']);
        $payload = json_decode($response->body, true, 32, JSON_THROW_ON_ERROR);
        self::assertSame('Bearer', $payload['token_type']);
        self::assertSame('user-a', $payload['user_id']);
        self::assertSame(64, strlen($payload['access_token']));

        $context = $this->controller->handle(new HttpRequest(
            'POST',
            '/api/v1/auth/context',
            ['Authorization' => 'Bearer ' . $payload['access_token']],
            '{"tenant_id":"tenant-a"}'
        ), $this->now);
        self::assertSame(200, $context->status);
        self::assertSame('owner', json_decode($context->body, true, 32, JSON_THROW_ON_ERROR)['role']);
    }

    public function testInvalidCredentialsAreGenericAndCountedByLimiter(): void
    {
        $response = $this->controller->handle(new HttpRequest(
            'POST',
            '/api/v1/auth/login',
            [],
            '{"email":"owner@example.com","password":"wrong"}',
            'trusted-client-key'
        ), $this->now);

        self::assertSame(401, $response->status);
        self::assertSame('Invalid credentials.', json_decode($response->body, true, 32, JSON_THROW_ON_ERROR)['error']);
        self::assertSame(1, $this->limiter->failures);
    }

    public function testRateLimitAndInvalidRequestAreRejected(): void
    {
        $this->limiter->allowed = false;
        $limited = $this->controller->handle(new HttpRequest(
            'POST', '/api/v1/auth/login', [], '{"email":"owner@example.com","password":"x"}', 'trusted-client-key'
        ), $this->now);
        self::assertSame(429, $limited->status);
        self::assertSame('30', $limited->headers['Retry-After']);

        $invalid = $this->controller->handle(new HttpRequest('POST', '/api/v1/auth/login', [], '{', 'trusted-client-key'), $this->now);
        self::assertSame(400, $invalid->status);
    }

    public function testLogoutRevokesBearerTokenAndWrongMethodsAreRejected(): void
    {
        $login = $this->controller->handle(new HttpRequest(
            'POST', '/api/v1/auth/login', [], '{"email":"owner@example.com","password":"secure password"}', 'trusted-client-key'
        ), $this->now);
        $token = json_decode($login->body, true, 32, JSON_THROW_ON_ERROR)['access_token'];

        $logout = $this->controller->handle(new HttpRequest(
            'POST', '/api/v1/auth/logout', ['Authorization' => 'Bearer ' . $token]
        ), $this->now);
        self::assertSame(204, $logout->status);

        $context = $this->controller->handle(new HttpRequest(
            'POST', '/api/v1/auth/context', ['Authorization' => 'Bearer ' . $token], '{"tenant_id":"tenant-a"}'
        ), $this->now);
        self::assertSame(403, $context->status);

        $wrongMethod = $this->controller->handle(new HttpRequest('GET', '/api/v1/auth/login'), $this->now);
        self::assertSame(405, $wrongMethod->status);
        self::assertSame('POST', $wrongMethod->headers['Allow']);
    }

    public function testUnknownRouteAndOversizedBodyAreRejected(): void
    {
        self::assertSame(404, $this->controller->handle(new HttpRequest('POST', '/unknown'), $this->now)->status);
        self::assertSame(413, $this->controller->handle(new HttpRequest(
            'POST', '/api/v1/auth/login', [], str_repeat('x', 8193), 'trusted-client-key'
        ), $this->now)->status);
    }
}

final class TestLoginRateLimiter implements LoginRateLimiter
{
    public bool $allowed = true;
    public int $failures = 0;

    public function isAllowed(string $clientKey, string $normalizedEmail, DateTimeImmutable $now): bool
    {
        return $this->allowed;
    }

    public function recordFailure(string $clientKey, string $normalizedEmail, DateTimeImmutable $now): void
    {
        ++$this->failures;
    }

    public function recordSuccess(string $clientKey, string $normalizedEmail, DateTimeImmutable $now): void
    {
        $this->failures = 0;
    }

    public function retryAfterSeconds(string $clientKey, string $normalizedEmail, DateTimeImmutable $now): int
    {
        return 30;
    }
}
