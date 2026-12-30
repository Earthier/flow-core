<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Http;

use JsonException;

final readonly class HttpResponse
{
    /** @param array<string, string> $headers */
    public function __construct(
        public int $status,
        public array $headers = [],
        public string $body = '',
    ) {
    }

    /** @param array<string, mixed> $payload */
    public static function json(int $status, array $payload, array $headers = []): self
    {
        try {
            $body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        } catch (JsonException $exception) {
            throw new \RuntimeException('HTTP response payload is not JSON-serializable.', 0, $exception);
        }

        return new self($status, array_merge([
            'Content-Type' => 'application/json; charset=utf-8',
            'Cache-Control' => 'no-store',
            'Pragma' => 'no-cache',
        ], $headers), $body);
    }
}
