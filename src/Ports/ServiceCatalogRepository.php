<?php
declare(strict_types=1);
namespace BridgeWork\FlowCore\Ports;
use BridgeWork\FlowCore\Catalog\ServiceDefinition;
interface ServiceCatalogRepository {
 public function findForTenant(string $tenantId,string $serviceId): ?ServiceDefinition;
 /** @return list<ServiceDefinition> */ public function listForTenant(string $tenantId,bool $activeOnly=false): array;
 public function saveForTenant(string $tenantId,ServiceDefinition $service): void;
}