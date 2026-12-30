<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Application;

use BridgeWork\FlowCore\Authorization\AuthorizationException;
use BridgeWork\FlowCore\Authorization\CapabilityPolicy;
use BridgeWork\FlowCore\Ports\RegisterSessionReportRepository;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final readonly class RegisterSessionReportService
{
    public function __construct(
        private RegisterSessionReportRepository $reports,
        private CapabilityPolicy $policy,
    ) {}

    /** @return array{from:string,to:string,timezone:string,total:int,limit:int,offset:int,has_more:bool,items:list<array<string,mixed>>} */
    public function sessionSummary(string $tenantId, string $actorId, string $role, string $from, string $to, int $limit = 25, int $offset = 0): array
    {
        if (trim($tenantId) === '' || trim($actorId) === '' || trim($role) === '') {
            throw new InvalidArgumentException('Trusted tenant, actor, and role are required.');
        }
        if (!$this->policy->allows($role, 'report.read')) {
            throw new AuthorizationException('Actor is not authorized to read reports.');
        }
        if ($limit < 1 || $limit > 100 || $offset < 0) {
            throw new InvalidArgumentException('Pagination values are outside the allowed range.');
        }
        try {
            $start = new DateTimeImmutable($from);
            $end = new DateTimeImmutable($to);
        } catch (\Throwable $error) {
            throw new InvalidArgumentException('Report dates must be valid RFC 3339 date-times.', 0, $error);
        }
        if (!self::hasTimezone($from) || !self::hasTimezone($to) || $end <= $start) {
            throw new InvalidArgumentException('Report dates must include timezones and form a positive range.');
        }
        if (($end->getTimestamp() - $start->getTimestamp()) > 31 * 86400) {
            throw new InvalidArgumentException('A report range cannot exceed 31 days.');
        }
        $utc = new DateTimeZone('UTC');
        $start = $start->setTimezone($utc);
        $end = $end->setTimezone($utc);
        $fromMicros = ((int) $start->format('U')) * 1_000_000 + (int) $start->format('u');
        $toMicros = ((int) $end->format('U')) * 1_000_000 + (int) $end->format('u');
        $result = $this->reports->sessionSummary($tenantId, $fromMicros, $toMicros, $limit, $offset);
        return [
            'from' => $start->format(DATE_ATOM), 'to' => $end->format(DATE_ATOM),
            'timezone' => 'UTC', 'total' => $result['total'], 'limit' => $limit,
            'offset' => $offset, 'has_more' => $offset + count($result['items']) < $result['total'],
            'items' => $result['items'],
        ];
    }

    private static function hasTimezone(string $value): bool
    {
        return preg_match('/(?:Z|[+-][0-9]{2}:[0-9]{2})\z/i', trim($value)) === 1;
    }
}
