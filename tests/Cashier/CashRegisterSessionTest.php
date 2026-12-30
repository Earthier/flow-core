<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Tests\Cashier;

use BridgeWork\FlowCore\Cashier\CashMovementType;
use BridgeWork\FlowCore\Cashier\CashRegisterMovement;
use BridgeWork\FlowCore\Cashier\CashRegisterSession;
use BridgeWork\FlowCore\Shared\Money;
use DateTimeImmutable;
use DomainException;
use PHPUnit\Framework\TestCase;

final class CashRegisterSessionTest extends TestCase
{
    public function testRecordsCashMovementsAndClosesWithVariance(): void
    {
        $session = CashRegisterSession::open('session-1', 'register-1', 'staff-1', new DateTimeImmutable('2026-12-30T09:00:00Z'), new Money(10000, 'EGP'));
        $session = $session->record(new CashRegisterMovement(CashMovementType::CashSale, new Money(2500, 'EGP'), 'sale-1'));
        $session = $session->record(new CashRegisterMovement(CashMovementType::CashExpense, new Money(500, 'EGP'), 'expense-1'));

        self::assertSame('register-1', $session->registerId);
        self::assertSame(12000, $session->expectedBalance()->minor);

        $closed = $session->close(new Money(11900, 'EGP'), new DateTimeImmutable('2026-12-30T18:00:00Z'), 'manager-1');
        self::assertFalse($closed->isOpen());
        self::assertSame(-100, $closed->closeout?->variance->minor);
        self::assertTrue($session->isOpen(), 'Immutable close must not mutate the original session.');
    }

    public function testClosedSessionRejectsFurtherMovements(): void
    {
        $session = CashRegisterSession::open('session-1', 'register-1', 'staff-1', new DateTimeImmutable('2026-12-30T09:00:00Z'), new Money(10000, 'EGP'));
        $closed = $session->close(new Money(10000, 'EGP'), new DateTimeImmutable('2026-12-30T18:00:00Z'), 'manager-1');

        $this->expectException(DomainException::class);
        $closed->record(new CashRegisterMovement(CashMovementType::CashSale, new Money(500, 'EGP'), 'sale-2'));
    }
    public function testRejectsDuplicateMovementReference(): void
    {
        $session = CashRegisterSession::open('session-1', 'register-1', 'staff-1', new DateTimeImmutable('2026-12-30T09:00:00Z'), new Money(10000, 'EGP'));
        $movement = new CashRegisterMovement(CashMovementType::CashSale, new Money(500, 'EGP'), 'sale-1');
        $session = $session->record($movement);

        $this->expectException(DomainException::class);
        $session->record($movement);
    }

    public function testAppliesSignedDrawerAdjustment(): void
    {
        $session = CashRegisterSession::open('session-1', 'register-1', 'staff-1', new DateTimeImmutable('2026-12-30T09:00:00Z'), new Money(10000, 'EGP'));
        $session = $session->record(CashRegisterMovement::adjustment(new Money(-100, 'EGP'), 'adjustment-1'));

        self::assertSame(9900, $session->expectedBalance()->minor);
    }

}
