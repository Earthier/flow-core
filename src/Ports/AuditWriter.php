<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Ports;

use BridgeWork\FlowCore\Audit\AuditEvent;

interface AuditWriter
{
    /** Append an event; implementations should make audit records immutable. */
    public function append(AuditEvent $event): void;
}
