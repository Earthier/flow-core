<?php
declare(strict_types=1);
namespace BridgeWork\FlowCore\Ports;
use BridgeWork\FlowCore\Booking\WeeklySchedule;
interface StaffScheduleRepository {
 public function findForTenantStaff(string $tenantId,string $staffId): ?WeeklySchedule;
 public function saveForTenantStaff(string $tenantId,string $staffId,WeeklySchedule $schedule): void;
}