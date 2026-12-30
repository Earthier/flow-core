<?php
declare(strict_types=1);
namespace BridgeWork\FlowCore\Adapters\Sqlite;
use BridgeWork\FlowCore\Booking\WeeklySchedule;
use BridgeWork\FlowCore\Ports\StaffScheduleRepository;
use PDO;
use RuntimeException;
use Throwable;
final class SqliteStaffScheduleRepository implements StaffScheduleRepository {
 public function __construct(private readonly PDO $connection) {}
 public function findForTenantStaff(string $tenantId,string $staffId): ?WeeklySchedule {
  $q=$this->connection->prepare('SELECT timezone FROM staff_schedules WHERE tenant_id=:t AND staff_id=:s');$q->execute(['t'=>$tenantId,'s'=>$staffId]);$zone=$q->fetchColumn();if($zone===false)return null;
  $q=$this->connection->prepare('SELECT weekday,start_time,end_time FROM staff_schedule_windows WHERE tenant_id=:t AND staff_id=:s ORDER BY weekday,position');$q->execute(['t'=>$tenantId,'s'=>$staffId]);$out=[];while(($x=$q->fetch(PDO::FETCH_ASSOC))!==false)$out[(int)$x['weekday']][]=[(string)$x['start_time'],(string)$x['end_time']];return new WeeklySchedule($out,(string)$zone);
 }
 public function saveForTenantStaff(string $tenantId,string $staffId,WeeklySchedule $schedule): void {
  if(trim($tenantId)===''||trim($staffId)==='')throw new RuntimeException('Tenant and staff IDs are required.');
  $owns=!$this->connection->inTransaction();if($owns)$this->connection->beginTransaction();
  try {
   $q=$this->connection->prepare('INSERT INTO staff_schedules(tenant_id,staff_id,timezone) VALUES(:t,:s,:z) ON CONFLICT(tenant_id,staff_id) DO UPDATE SET timezone=excluded.timezone');$q->execute(['t'=>$tenantId,'s'=>$staffId,'z'=>$schedule->timezone()]);
   $q=$this->connection->prepare('DELETE FROM staff_schedule_windows WHERE tenant_id=:t AND staff_id=:s');$q->execute(['t'=>$tenantId,'s'=>$staffId]);
   $q=$this->connection->prepare('INSERT INTO staff_schedule_windows(tenant_id,staff_id,weekday,position,start_time,end_time) VALUES(:t,:s,:d,:p,:a,:b)');
   foreach($schedule->windows() as $day=>$windows)foreach($windows as $pos=>[$start,$end])$q->execute(['t'=>$tenantId,'s'=>$staffId,'d'=>$day,'p'=>$pos,'a'=>$start,'b'=>$end]);
   if($owns)$this->connection->commit();
  }catch(Throwable $e){if($owns&&$this->connection->inTransaction())$this->connection->rollBack();throw $e;}
 }
}