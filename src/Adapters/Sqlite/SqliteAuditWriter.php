<?php

declare(strict_types=1);

namespace BridgeWork\\FlowCore\\Adapters\\Sqlite;

use BridgeWork\\FlowCore\\Audit\\AuditEvent;
use BridgeWork\\FlowCore\\Ports\\AuditWriter;
use DateTimeZone;
use PDO;
use RuntimeException;
use JsonException;

final class SqliteAuditWriter implements AuditWriter
{
    public function __construct(private readonly PDO $connection)
    {
    }

    public function append(AuditEvent $event): void
    {
        try {
            $metadata = json_encode($event->metadata, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Audit metadata could not be encoded as JSON.', 0, $exception);
        }

        $statement = $this->connection->prepare(
            'INSERT INTO audit_events
             (tenant_id, id, actor_id, event_type, subject_type, subject_id, occurred_at, metadata_json)
             VALUES (:tenant_id, :id, :actor_id, :event_type, :subject_type, :subject_id, :occurred_at, :metadata_json)'
        );
        $statement->execute([
            'tenant_id' => $event->tenantId,
            'id' => $event->id,
            'actor_id' => $event->actorId,
            'event_type' => $event->eventType,
            'subject_type' => $event->aggregateType,
            'subject_id' => $event->aggregateId,
            'occurred_at' => ($event->occurredAt->getTimestamp() * 1_000_000)
                + (int) $event->occurredAt->format('u'),
            'metadata_json' => $metadata,
        ]);
    }
}
