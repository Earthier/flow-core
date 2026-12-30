<?php
declare(strict_types=1);
namespace BridgeWork\FlowCore\Tests\Adapters\Sqlite;
use BridgeWork\FlowCore\Adapters\Sqlite\SqliteBookingSchedulePolicy;
use BridgeWork\FlowCore\Adapters\Sqlite\SqliteServiceCatalogRepository;
use BridgeWork\FlowCore\Adapters\Sqlite\SqliteStaffDirectoryRepository;
use BridgeWork\FlowCore\Adapters\Sqlite\SqliteStaffScheduleRepository;
use BridgeWork\FlowCore\Adapters\Sqlite\SqliteTenantBusinessHoursRepository;
use BridgeWork\FlowCore\Booking\TimeRange;
use BridgeWork\FlowCore\Booking\WeeklySchedule;
use BridgeWork\FlowCore\Catalog\ServiceDefinition;
use BridgeWork\FlowCore\Catalog\StaffMember;
use BridgeWork\FlowCore\Shared\Money;
use DateTimeImmutable;
use DomainException;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;
final class SqliteBusinessConfigurationTest extends TestCase {
 private PDO $db; private SqliteServiceCatalogRepository $services; private SqliteStaffDirectoryRepository $staff;
 private SqliteStaffScheduleRepository $staffSchedules; private SqliteTenantBusinessHoursRepository $hours;
 protected function setUp(): void {
  if(!in_array('sqlite',PDO::getAvailableDrivers(),true))self::markTestSkipped('PDO SQLite driver is not installed.');
  $this->db=new PDO('sqlite::memory:');$this->db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);$this->db->exec('PRAGMA foreign_keys=ON');
  foreach(['001_initial_schema.sql','005_business_configuration.sql'] as $f){$p=dirname(__DIR__,3).'/adapters/sqlite/migrations/'.$f;$sql=file_get_contents($p);if($sql===false)throw new RuntimeException('Cannot read '.$f);$this->db->exec($sql);}
  $this->db->exec("INSERT INTO tenants(id,created_at) VALUES('tenant-a',1),('tenant-b',1)");
  $this->services=new SqliteServiceCatalogRepository($this->db);$this->staff=new SqliteStaffDirectoryRepository($this->db);$this->staffSchedules=new SqliteStaffScheduleRepository($this->db);$this->hours=new SqliteTenantBusinessHoursRepository($this->db);
 }
 public function testCatalogAndStaffAreTenantScopedAndFilterInactiveRecords(): void {
  $this->services->saveForTenant('tenant-a',new ServiceDefinition('svc','Consultation',1800,new Money(2500,'EGP'),300));
  $this->services->saveForTenant('tenant-a',new ServiceDefinition('off','Archived',600,new Money(0,'EGP'),0,false));
  self::assertSame(2500,$this->services->findForTenant('tenant-a','svc')?->basePrice->minor);self::assertNull($this->services->findForTenant('tenant-b','svc'));self::assertCount(1,$this->services->listForTenant('tenant-a',true));
  $this->staff->saveForTenant('tenant-a',new StaffMember('staff','Alex'));self::assertSame('Alex',$this->staff->findForTenant('tenant-a','staff')?->name);self::assertNull($this->staff->findForTenant('tenant-b','staff'));
 }
 public function testSchedulesRoundTripWithTimezoneAndWindows(): void {
  $this->staff->saveForTenant('tenant-a',new StaffMember('staff','Alex'));$s=new WeeklySchedule([1=>[['09:00','12:00'],['13:00','17:00']]],'Africa/Cairo');
  $this->hours->saveForTenant('tenant-a',$s);$this->staffSchedules->saveForTenantStaff('tenant-a','staff',$s);
  self::assertSame('Africa/Cairo',$this->hours->findForTenant('tenant-a')?->timezone());self::assertSame($s->windows(),$this->hours->findForTenant('tenant-a')?->windows());self::assertSame($s->windows(),$this->staffSchedules->findForTenantStaff('tenant-a','staff')?->windows());self::assertNull($this->hours->findForTenant('tenant-b'));
 }
 public function testSchedulePolicyChecksBusinessAndStaffHoursAndActiveState(): void {
  $this->staff->saveForTenant('tenant-a',new StaffMember('staff','Alex'));$this->hours->saveForTenant('tenant-a',new WeeklySchedule([3=>[['09:00','18:00']]],'Africa/Cairo'));$this->staffSchedules->saveForTenantStaff('tenant-a','staff',new WeeklySchedule([3=>[['10:00','16:00']]],'Africa/Cairo'));
  $p=new SqliteBookingSchedulePolicy($this->hours,$this->staff,$this->staffSchedules);$inside=new TimeRange(new DateTimeImmutable('2026-12-30T10:00:00+02:00'),new DateTimeImmutable('2026-12-30T10:30:00+02:00'));$p->assertBookable('tenant-a','staff',$inside);$p->assertBookable('tenant-a',null,$inside);
  $outside=new TimeRange(new DateTimeImmutable('2026-12-30T16:00:00+02:00'),new DateTimeImmutable('2026-12-30T16:30:00+02:00'));
  try{$p->assertBookable('tenant-a','staff',$outside);self::fail('Expected staff schedule rejection.');}catch(DomainException){}
  $this->staff->saveForTenant('tenant-a',new StaffMember('staff','Alex',false));$this->expectException(DomainException::class);$p->assertBookable('tenant-a','staff',$inside);
 }
}
