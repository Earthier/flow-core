<?php
declare(strict_types=1);
namespace BridgeWork\FlowCore\Adapters\Sqlite;
use BridgeWork\FlowCore\Booking\WeeklySchedule;
use BridgeWork\FlowCore\Ports\TenantBusinessHoursRepository;
use PDO;
use RuntimeException;
use Throwable;
final class SqliteTenantBusinessHoursRepository implements TenantBusinessHoursRepository {
 public function __construct(private readonly PDO $connection) {}
 public function findForTenant(string $tenantId): ?WeeklySchedule {
  $q=$this->connection->prepare('SELECT timezone FROM tenant_business_hours WHERE tenant_id=:t');$q->execute(['t'=>$tenantId]);$zone=$q->fetchColumn();if($zone===false)return null;
  $q=$this->connection->prepare('SELECT weekday,start_time,end_time FROM tenant_business_hour_windows WHERE tenant_id=:t ORDER BY weekday,position');$q->execute(['t'=>$tenantId]);$out=[];while(($x=$q->fetch(PDO::FETCH_ASSOC))!==false)$out[(int)$x['weekday']][]=[(string)$x['start_time'],(string)$x['end_time']];return new WeeklySchedule($out,(string)$zone);
 }
 public function saveForTenant(string $tenantId,WeeklySchedule $schedule): void {
  if(trim($tenantId)==='')throw new RuntimeException('Tenant ID is required.');
  $owns=!$this->connection->inTransaction();if($owns)$this->connection->beginTransaction();
  try {
   $q=$this->connection->prepare('INSERT INTO tenant_business_hours(tenant_id,timezone) VALUES(:t,:z) ON CONFLICT(tenant_id) DO UPDATE SET timezone=excluded.timezone');$q->execute(['t'=>$tenantId,'z'=>$schedule->timezone()]);
   $q=$this->connection->prepare('DELETE FROM tenant_business_hour_windows WHERE tenant_id=:t');$q->execute(['t'=>$tenantId]);
   $q=$this->connection->prepare('INSERT INTO tenant_business_hour_windows(tenant_id,weekday,position,start_time,end_time) VALUES(:t,:d,:p,:a,:b)');
   foreach($schedule->windows() as $day=>$windows)foreach($windows as $pos=>[$start,$end])$q->execute(['t'=>$tenantId,'d'=>$day,'p'=>$pos,'a'=>$start,'b'=>$end]);
   if($owns)$this->connection->commit();
  }catch(Throwable $e){if($owns&&$this->connection->inTransaction())$this->connection->rollBack();throw $e;}
 }
}