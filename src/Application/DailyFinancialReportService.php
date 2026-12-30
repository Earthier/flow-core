<?php

declare(strict_types=1);

namespace BridgeWork\\FlowCore\\Application;

use BridgeWork\\FlowCore\\Authorization\\AuthorizationException;
use BridgeWork\\FlowCore\\Authorization\\CapabilityPolicy;
use BridgeWork\\FlowCore\\Ports\\DailyFinancialReportRepository;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/** Produces a tenant-scoped UTC calendar-day summary without mixing currencies. */
final readonly class DailyFinancialReportService
{
    public function __construct(
        private DailyFinancialReportRepository $reports,
        private CapabilityPolicy $policy,
    ) {}

    /** @return array{date:string,currencies:list<array{currency:string,payments_minor:int,payment_count:int,refunds_minor:int,refund_count:int,net_collected_minor:int}>} */
    public function summarize(string $tenantId, string $actorId, string $role, string $date): array
    {
        if (trim($tenantId) === '' || trim($actorId) === '' || trim($role) === '') {
            throw new InvalidArgumentException('Tenant, actor, and role must come from trusted authenticated context.');
        }
        if (!$this->policy->allows($role, 'report.read')) {
            throw new AuthorizationException('Actor is not authorized to read operational reports.');
        }

        $start = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC'));
        $errors = DateTimeImmutable::getLastErrors();
        if ($start === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $start->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException('Report date must be a valid YYYY-MM-DD calendar date.');
        }
        $end = $start->modify('+1 day');
        $data = $this->reports->summarize(
            $tenantId,
            (int) $start->format('U') * 1_000_000,
            (int) $end->format('U') * 1_000_000,
        );

        $totals = [];
        foreach ($data['payments'] as $payment) {
            $currency = $payment['currency'];
            $totals[$currency] ??= ['currency' => $currency, 'payments_minor' => 0, 'payment_count' => 0, 'refunds_minor' => 0, 'refund_count' => 0, 'net_collected_minor' => 0];
            $totals[$currency]['payments_minor'] += $payment['total_minor'];
            $totals[$currency]['payment_count'] += $payment['count'];
        }
        foreach ($data['refunds'] as $refund) {
            $currency = $refund['currency'];
            $totals[$currency] ??= ['currency' => $currency, 'payments_minor' => 0, 'payment_count' => 0, 'refunds_minor' => 0, 'refund_count' => 0, 'net_collected_minor' => 0];
            $totals[$currency]['refunds_minor'] += $refund['total_minor'];
            $totals[$currency]['refund_count'] += $refund['count'];
        }
        ksort($totals);
        foreach ($totals as &$total) {
            $total['net_collected_minor'] = $total['payments_minor'] - $total['refunds_minor'];
        }
        unset($total);

        return ['date' => $date, 'currencies' => array_values($totals)];
    }
}
