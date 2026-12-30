<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Http;

use BridgeWork\FlowCore\Application\AuthenticationService;
use BridgeWork\FlowCore\Ports\LoginRateLimiter;
use DateTimeImmutable;
use JsonException;

final class AuthenticationController
{
    public function __construct(
        private readonly AuthenticationService $authentication,
        private readonly LoginRateLimiter $rateLimiter,
    ) {
    }

    public function handle(HttpRequest $request, DateTimeImmutable $now): HttpResponse
    {
        $routes = [
            '/api/v1/auth/login' => 'login',
            '/api/v1/auth/context' => 'context',
            '/api/v1/auth/logout' => 'logout',
        ];
        $action = $routes[$request->path] ?? null;
        if ($action === null) {
            return HttpResponse::json(404, ['error' => 'Not found.']);
        }
        if (strtoupper($request->method) !== 'POST') {
            return HttpResponse::json(405, ['error' => 'Method not allowed.'], ['Allow' => 'POST']);
        }

        return match ($action) {
            'login' => $this->login($request, $now),
            'context' => $this->context($request, $now),
            'logout' => $this->logout($request, $now),
        };
    }

    private function login(HttpRequest $request, DateTimeImmutable $now): HttpResponse
    {
        if (strlen($request->body) > 8192) {
            return HttpResponse::json(413, ['error' => 'Request too large.']);
        }
        $payload = $this->decodeJson($request->body);
        if ($payload === null || !is_string($payload['email'] ?? null) || !is_string($payload['password'] ?? null)) {
            return HttpResponse::json(400, ['error' => 'Invalid request.']);
        }

        $email = strtolower(trim($payload['email']));
        $clientKey = trim($request->clientKey);
        if ($clientKey === '') {
            return HttpResponse::json(503, ['error' => 'Authentication is temporarily unavailable.']);
        }
        if (!$this->rateLimiter->isAllowed($clientKey, $email, $now)) {
            $retryAfter = max(1, $this->rateLimiter->retryAfterSeconds($clientKey, $email, $now));
            return HttpResponse::json(429, ['error' => 'Too many attempts.'], ['Retry-After' => (string) $retryAfter]);
        }

        $issued = $this->authentication->authenticate($email, $payload['password'], $now);
        if ($issued === null) {
            $this->rateLimiter->recordFailure($clientKey, $email, $now);
            return HttpResponse::json(401, ['error' => 'Invalid credentials.']);
        }

        $this->rateLimiter->recordSuccess($clientKey, $email, $now);
        return HttpResponse::json(200, [
            'token_type' => 'Bearer',
            'access_token' => $issued->token,
            'expires_at' => $issued->session->expiresAt->format(DATE_ATOM),
            'user_id' => $issued->user->id,
        ]);
    }

    private function context(HttpRequest $request, DateTimeImmutable $now): HttpResponse
    {
        if (strlen($request->body) > 8192) {
            return HttpResponse::json(413, ['error' => 'Request too large.']);
        }
        $token = $this->bearerToken($request->header('authorization'));
        $payload = $this->decodeJson($request->body);
        if ($token === null || $payload === null || !is_string($payload['tenant_id'] ?? null)) {
            return HttpResponse::json(401, ['error' => 'Authentication required.']);
        }

        $context = $this->authentication->resolveTenantContext($token, trim($payload['tenant_id']), $now);
        if ($context === null) {
            return HttpResponse::json(403, ['error' => 'Tenant access denied.']);
        }

        return HttpResponse::json(200, [
            'tenant_id' => $context->tenantId,
            'user_id' => $context->userId,
            'role' => $context->role,
        ]);
    }

    private function logout(HttpRequest $request, DateTimeImmutable $now): HttpResponse
    {
        $token = $this->bearerToken($request->header('authorization'));
        if ($token === null || !$this->authentication->revoke($token, $now)) {
            return HttpResponse::json(401, ['error' => 'Authentication required.']);
        }

        return new HttpResponse(204, ['Cache-Control' => 'no-store']);
    }

    /** @return array<string, mixed>|null */
    private function decodeJson(string $body): ?array
    {
        try {
            $decoded = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }

    private function bearerToken(?string $authorization): ?string
    {
        if ($authorization === null || !preg_match('/\ABearer ([a-f0-9]{64})\z/i', trim($authorization), $matches)) {
            return null;
        }

        return strtolower($matches[1]);
    }
}
