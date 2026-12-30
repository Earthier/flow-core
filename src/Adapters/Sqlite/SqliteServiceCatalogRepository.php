<?php
declare(strict_types=1);
namespace BridgeWork\FlowCore\Adapters\Sqlite;
use BridgeWork\FlowCore\Catalog\ServiceDefinition;
use BridgeWork\FlowCore\Ports\ServiceCatalogRepository;
use BridgeWork\FlowCore\Shared\Money;
use PDO;
use RuntimeException;
final class SqliteServiceCatalogRepository implements ServiceCatalogRepository {
 public function __construct(private readonly PDO $connection) {}
 public function findForTenant(string $tenantId,string $serviceId): ?ServiceDefinition {
  $q=$this->connection->prepare('SELECT id,name,duration_seconds,base_price_minor,currency,buffer_seconds,active FROM service_catalog WHERE tenant_id=:t AND id=:id');
  $q->execute(['t'=>$tenantId,'id'=>$serviceId]);$x=$q->fetch(PDO::FETCH_ASSOC);return $x===false?null:$this->hydrate($x);
 }
 public function listForTenant(string $tenantId,bool $activeOnly=false): array {
  $sql='SELECT id,name,duration_seconds,base_price_minor,currency,buffer_seconds,active FROM service_catalog WHERE tenant_id=:t'.($activeOnly?' AND active=1':'').' ORDER BY name COLLATE NOCASE,id';
  $q=$this->connection->prepare($sql);$q->execute(['t'=>$tenantId]);$out=[];while(($x=$q->fetch(PDO::FETCH_ASSOC))!==false)$out[]=$this->hydrate($x);return $out;
 }
 public function saveForTenant(string $tenantId,ServiceDefinition $s): void {
  if(trim($tenantId)==='')throw new RuntimeException('Tenant ID is required.');
  $q=$this->connection->prepare('INSERT INTO service_catalog(tenant_id,id,name,duration_seconds,base_price_minor,currency,buffer_seconds,active) VALUES(:t,:id,:n,:d,:p,:c,:b,:a) ON CONFLICT(tenant_id,id) DO UPDATE SET name=excluded.name,duration_seconds=excluded.duration_seconds,base_price_minor=excluded.base_price_minor,currency=excluded.currency,buffer_seconds=excluded.buffer_seconds,active=excluded.active');
  $q->execute(['t'=>$tenantId,'id'=>$s->id,'n'=>$s->name,'d'=>$s->durationSeconds,'p'=>$s->basePrice->minor,'c'=>$s->basePrice->currency,'b'=>$s->bufferSeconds,'a'=>$s->active?1:0]);
 }
 private function hydrate(array $x): ServiceDefinition {return new ServiceDefinition((string)$x['id'],(string)$x['name'],(int)$x['duration_seconds'],new Money((int)$x['base_price_minor'],(string)$x['currency']),(int)$x['buffer_seconds'],(bool)$x['active']);}
}