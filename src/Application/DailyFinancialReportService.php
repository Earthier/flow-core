<?php

declare(strict_types=1);

namespace BridgeWork\\FlowCore\\Application;

use BridgeWork\\FlowCore\\Authorization\\AuthorizationException;
use BridgeWork\\FlowCore\\Authorization\\CapabilityPolicy;
use BridgeWork\\FlowCore\\Ports\\DailyFinancialReportRepository;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/** Bounded, tenant-scoped daily financial reporting. All report days are UTC. */
final readonly class DailyFinancialReportService
{
    public function __construct(
        private DailyFinancialReportRepository $reports,
        private CapabilityPolicy $policy,
    ) {}

    /** @return array{from:string,to:string,timezone:string,items:list<array<string,mixed>>} */
    public function dailySummary(string $tenantId, string $actorId, string $role, string $from, string $to): array
    {
        if (trim($tenantId) === '' || trim($actorId) === '' || trim($role) === '') {
            throw new InvalidArgumentException('Trusted tenant, actor, and role are required.');
        }
        if (!$this->policy->allows($role, 'report.read')) {
            throw new AuthorizationException('Actor is not authorized to read reports.');
        }

        try {
            $start = new DateTimeImmutable($from);
            $end = new DateTimeImmutable($to);
        } catch (\\Throwable $error) {
            throw new InvalidArgumentException('Report dates must be valid RFC 3339 date-times.', 0, $error);
        }
        if (!self::hasExplicitTimezone($from) || !self::hasExplicitTimezone($to)) {
            throw new InvalidArgumentException('Report dates must include an explicit timezone.');
        }
        if ($end <= $start) {
            throw new InvalidArgumentException('The report end must be after its start.');
        }
        if (($end->getTimestamp() - $start->getTimestamp()) > 31 * 86400) {
            throw new InvalidArgumentException('A report range cannot exceed 31 days.');
        }

        $utc = new DateTimeZone('UTC');
        $start = $start->setTimezone($utc);
        $end = $end->setTimezone($utc);
        $fromMicros = ((int) $start->format('U')) * 1_000_000 + (int) $start->format('u');
        $toMicros = ((int) $end->format('U')) * 1_000_000 + (int) $end->format('u');

        return [
            'from' => $start->format(DATE_ATOM),
            'to' => $end->format(DATE_ATOM),
            'timezone' => 'UTC',
            'items' => $this->reports->dailySummary($tenantId, $fromMicros, $toMicros),
        ];
    }

    private static function hasExplicitTimezone(string $value): bool
    {
        return preg_match('/(?:Z|[+-][0-9]{2}:[0-9]{2})\\z/i', trim($value)) === 1;
    }
}
