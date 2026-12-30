<?php

declare(strict_types=1);

namespace BridgeWork\\FlowCore\\Tests\\Adapters\\Sqlite;

use BridgeWork\\FlowCore\\Adapters\\Sqlite\\SqliteAuditWriter;
use BridgeWork\\FlowCore\\Audit\\AuditEvent;
use DateTimeImmutable;
use PDO;
use PDOException;
use PHPUnit\\Framework\\TestCase;
use RuntimeException;

final class SqliteAuditWriterTest extends TestCase
{
    private PDO $database;
    private SqliteAuditWriter $writer;

    protected function setUp(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('PDO SQLite driver is not installed.');
        }

        $this->database = new PDO('sqlite::memory:');
        $migrationPath = dirname(__DIR__, 3) . '/adapters/sqlite/migrations/001_initial_schema.sql';
        $migration = file_get_contents($migrationPath);
        if ($migration === false) {
            throw new RuntimeException('Could not read the SQLite reference migration.');
        }
        $this->database->exec($migration);
        $this->database->exec("INSERT INTO tenants (id, created_at) VALUES ('tenant-a', 1)");
        $this->writer = new SqliteAuditWriter($this->database);
    }

    public function testAppendsTenantScopedAuditEventAndScalarMetadata(): void
    {
        $this->writer->append(new AuditEvent(
            id: 'event-a',
            tenantId: 'tenant-a',
            actorId: 'actor-a',
            eventType: 'booking.confirmed',
            aggregateType: 'appointment',
            aggregateId: 'booking-a',
            occurredAt: new DateTimeImmutable('2026-12-30T09:00:00.123456+02:00'),
            metadata: ['source' => 'reception', 'attempt' => 2, 'manual' => false]
        ));

        $row = $this->database->query("SELECT * FROM audit_events WHERE id = 'event-a'")->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row);
        self::assertSame('tenant-a', $row['tenant_id']);
        self::assertSame('actor-a', $row['actor_id']);
        self::assertSame('appointment', $row['subject_type']);
        self::assertSame('booking-a', $row['subject_id']);
        self::assertSame(
            ['source' => 'reception', 'attempt' => 2, 'manual' => false],
            json_decode((string) $row['metadata_json'], true, 512, JSON_THROW_ON_ERROR)
        );
    }

    public function testDatabaseRejectsUnknownTenant(): void
    {
        $this->expectException(PDOException::class);
        $this->writer->append(new AuditEvent(
            id: 'event-a',
            tenantId: 'missing-tenant',
            actorId: 'actor-a',
            eventType: 'booking.confirmed',
            aggregateType: 'appointment',
            aggregateId: 'booking-a',
            occurredAt: new DateTimeImmutable()
        ));
    }

    public function testDuplicateAuditEventIdIsRejected(): void
    {
        $event = new AuditEvent(
            id: 'event-a',
            tenantId: 'tenant-a',
            actorId: 'actor-a',
            eventType: 'booking.confirmed',
            aggregateType: 'appointment',
            aggregateId: 'booking-a',
            occurredAt: new DateTimeImmutable()
        );
        $this->writer->append($event);

        $this->expectException(PDOException::class);
        $this->writer->append($event);
    }
}
