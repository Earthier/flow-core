<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Tests\Audit;

use BridgeWork\FlowCore\Audit\AuditEvent;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class AuditEventTest extends TestCase
{
    public function testAcceptsScalarMetadata(): void
    {
        $event = new AuditEvent(
            'evt-1',
            'tenant-1',
            'actor-1',
            'appointment.confirmed',
            'appointment',
            'appt-1',
            new DateTimeImmutable(),
            ['source' => 'reception', 'changed' => true],
        );

        self::assertSame('appointment.confirmed', $event->eventType);
    }

    public function testRejectsNestedMetadata(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new AuditEvent(
            'evt-1',
            'tenant-1',
            'actor-1',
            'appointment.confirmed',
            'appointment',
            'appt-1',
            new DateTimeImmutable(),
            ['customer' => ['email' => 'private@example.test']],
        );
    }
}
