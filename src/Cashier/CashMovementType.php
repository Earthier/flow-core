<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Cashier;

enum CashMovementType: string
{
    case CashSale = 'cash_sale';
    case CashRefund = 'cash_refund';
    case CashExpense = 'cash_expense';
    case PaidIn = 'paid_in';
    case PaidOut = 'paid_out';
    case Adjustment = 'adjustment';
}
