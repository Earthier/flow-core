<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Tests\Visit;

use BridgeWork\FlowCore\Visit\VisitLifecycle;
use BridgeWork\FlowCore\Visit\VisitStatus;
use DomainException;
use PHPUnit\Framework\TestCase;

final class VisitLifecycleTest extends TestCase
{
    public function testVisitCanMoveFromServiceToPayment(): void
    {
        $lifecycle = new VisitLifecycle();

        self::assertSame(
            VisitStatus::AwaitingPayment,
            $lifecycle->transition(VisitStatus::ServiceCompleted, VisitStatus::AwaitingPayment)
        );
    }

    public function testCompletedVisitIsTerminal(): void
    {
        $this->expectException(DomainException::class);

        (new VisitLifecycle())->transition(VisitStatus::Completed, VisitStatus::InService);
    }
}