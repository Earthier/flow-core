<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Http;

final readonly class HttpRequest
{
    /** @var array<string, string> */
    private array $headers;

    /** @param array<string, string> $headers */
    public function __construct(
        public string $method,
        public string $path,
        array $headers = [],
        public string $body = '',
        public string $clientKey = '',
    ) {
        $normalized = [];
        foreach ($headers as $name => $value) {
            $normalized[strtolower(trim($name))] = trim($value);
        }
        $this->headers = $normalized;
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower(trim($name))] ?? null;
    }
}
