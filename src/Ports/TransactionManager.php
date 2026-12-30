<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Ports;

interface TransactionManager
{
    /** Execute the callback atomically or throw and roll back. */
    public function run(callable $operation): mixed;
}
