<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Tests\Shared;

use BridgeWork\FlowCore\Shared\IdempotencyKey;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class IdempotencyKeyTest extends TestCase
{
    public function testValidKeyIsTrimmed(): void
    {
        self::assertSame('request-123', IdempotencyKey::fromString(' request-123 ')->value);
    }

    public function testEmptyKeyIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        IdempotencyKey::fromString('  ');
    }

    public function testUnsupportedCharactersAreRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        IdempotencyKey::fromString('request/123');
    }
}