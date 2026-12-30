<?php
declare(strict_types=1);
namespace BridgeWork\FlowCore\Ports;
use BridgeWork\FlowCore\Catalog\StaffMember;
interface StaffDirectoryRepository {
 public function findForTenant(string $tenantId,string $staffId): ?StaffMember;
 /** @return list<StaffMember> */ public function listForTenant(string $tenantId,bool $activeOnly=false): array;
 public function saveForTenant(string $tenantId,StaffMember $staffMember): void;
}