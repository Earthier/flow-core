<?php
declare(strict_types=1);
namespace BridgeWork\FlowCore\Ports;
use BridgeWork\FlowCore\Booking\WeeklySchedule;
interface TenantBusinessHoursRepository {
 public function findForTenant(string $tenantId): ?WeeklySchedule;
 public function saveForTenant(string $tenantId,WeeklySchedule $schedule): void;
}