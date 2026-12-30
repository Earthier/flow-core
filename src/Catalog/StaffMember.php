<?php
declare(strict_types=1);
namespace BridgeWork\FlowCore\Catalog;
use InvalidArgumentException;
final readonly class StaffMember {
 public function __construct(public string $id,public string $name,public bool $active=true) {
  if(trim($id)===''||trim($name)==='') throw new InvalidArgumentException('Staff ID and name are required.');
 }
}