<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Visit;

enum VisitStatus: string
{
    case CheckedIn = 'checked_in';
    case InService = 'in_service';
    case ServiceCompleted = 'service_completed';
    case AwaitingPayment = 'awaiting_payment';
    case Completed = 'completed';
    case Voided = 'voided';
}