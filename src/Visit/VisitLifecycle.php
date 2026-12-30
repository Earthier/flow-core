<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Visit;

use DomainException;

final class VisitLifecycle
{
    /** @var array<string, list<VisitStatus>> */
    private const TRANSITIONS = [
        'checked_in' => [VisitStatus::InService, VisitStatus::Voided],
        'in_service' => [VisitStatus::ServiceCompleted, VisitStatus::Voided],
        'service_completed' => [VisitStatus::AwaitingPayment, VisitStatus::Completed],
        'awaiting_payment' => [VisitStatus::Completed],
        'completed' => [],
        'voided' => [],
    ];

    public function canTransition(VisitStatus $from, VisitStatus $to): bool
    {
        return in_array($to, self::TRANSITIONS[$from->value], true);
    }

    public function transition(VisitStatus $from, VisitStatus $to): VisitStatus
    {
        if (!$this->canTransition($from, $to)) {
            throw new DomainException(sprintf(
                'Invalid visit transition: %s -> %s.',
                $from->value,
                $to->value
            ));
        }

        return $to;
    }

    /** @return list<VisitStatus> */
    public function allowedNextStatuses(VisitStatus $from): array
    {
        return self::TRANSITIONS[$from->value];
    }
}