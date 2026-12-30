<?php
declare(strict_types=1);
namespace BridgeWork\FlowCore\Adapters\Sqlite;
use BridgeWork\FlowCore\Catalog\StaffMember;
use BridgeWork\FlowCore\Ports\StaffDirectoryRepository;
use PDO;
use RuntimeException;
final class SqliteStaffDirectoryRepository implements StaffDirectoryRepository {
 public function __construct(private readonly PDO $connection) {}
 public function findForTenant(string $tenantId,string $staffId): ?StaffMember {
  $q=$this->connection->prepare('SELECT id,name,active FROM staff_members WHERE tenant_id=:t AND id=:id');$q->execute(['t'=>$tenantId,'id'=>$staffId]);$x=$q->fetch(PDO::FETCH_ASSOC);return $x===false?null:new StaffMember((string)$x['id'],(string)$x['name'],(bool)$x['active']);
 }
 public function listForTenant(string $tenantId,bool $activeOnly=false): array {
  $q=$this->connection->prepare('SELECT id,name,active FROM staff_members WHERE tenant_id=:t'.($activeOnly?' AND active=1':'').' ORDER BY name COLLATE NOCASE,id');$q->execute(['t'=>$tenantId]);$out=[];while(($x=$q->fetch(PDO::FETCH_ASSOC))!==false)$out[]=new StaffMember((string)$x['id'],(string)$x['name'],(bool)$x['active']);return $out;
 }
 public function saveForTenant(string $tenantId,StaffMember $s): void {
  if(trim($tenantId)==='')throw new RuntimeException('Tenant ID is required.');
  $q=$this->connection->prepare('INSERT INTO staff_members(tenant_id,id,name,active) VALUES(:t,:id,:n,:a) ON CONFLICT(tenant_id,id) DO UPDATE SET name=excluded.name,active=excluded.active');$q->execute(['t'=>$tenantId,'id'=>$s->id,'n'=>$s->name,'a'=>$s->active?1:0]);
 }
}