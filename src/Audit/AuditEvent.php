<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Audit;

use DateTimeImmutable;
use InvalidArgumentException;

/** Minimal audit metadata. Do not place customer PII, secrets, or payment credentials in metadata. */
final readonly class AuditEvent
{
    /** @param array<string, scalar|null> $metadata */
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $actorId,
        public string $eventType,
        public string $aggregateType,
        public string $aggregateId,
        public DateTimeImmutable $occurredAt,
        public array $metadata = [],
    ) {
        foreach ([$id, $tenantId, $actorId, $eventType, $aggregateType, $aggregateId] as $value) {
            if (trim($value) === '') {
                throw new InvalidArgumentException('Audit event identifiers and type fields are required.');
            }
        }

        foreach ($metadata as $key => $value) {
            if (!is_string($key) || trim($key) === '' || (!is_scalar($value) && $value !== null)) {
                throw new InvalidArgumentException('Audit metadata must contain named scalar values only.');
            }
        }
    }
}
