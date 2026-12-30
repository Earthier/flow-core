<?php
declare(strict_types=1);
namespace BridgeWork\FlowCore\Adapters\Sqlite;
use BridgeWork\FlowCore\Booking\TimeRange;
use BridgeWork\FlowCore\Booking\WeeklySchedule;
use BridgeWork\FlowCore\Ports\BookingSchedulePolicy;
use BridgeWork\FlowCore\Ports\StaffDirectoryRepository;
use BridgeWork\FlowCore\Ports\StaffScheduleRepository;
use BridgeWork\FlowCore\Ports\TenantBusinessHoursRepository;
use DomainException;
final readonly class SqliteBookingSchedulePolicy implements BookingSchedulePolicy {
 public function __construct(private TenantBusinessHoursRepository $businessHours,private StaffDirectoryRepository $staff,private StaffScheduleRepository $staffSchedules) {}
 public function assertBookable(string $tenantId,?string $staffId,TimeRange $requestedTime): void {
  $business=$this->businessHours->findForTenant($tenantId);
  if($business===null||!$this->contained($business,$requestedTime))throw new DomainException('Requested time is outside configured business hours.');
  if($staffId===null)return;
  $member=$this->staff->findForTenant($tenantId,$staffId);
  if($member===null||!$member->active)throw new DomainException('Requested staff member is not active for this tenant.');
  $schedule=$this->staffSchedules->findForTenantStaff($tenantId,$staffId);
  if($schedule===null||!$this->contained($schedule,$requestedTime))throw new DomainException('Requested time is outside the staff member working schedule.');
 }
 private function contained(WeeklySchedule $schedule,TimeRange $requested): bool {
  foreach($schedule->windowsForDate($requested->start) as $window)if($window->contains($requested))return true;return false;
 }
}