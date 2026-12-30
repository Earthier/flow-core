<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Tests\Adapters\Sqlite;

use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SqliteSchemaTest extends TestCase
{
    private PDO $database;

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
    }

    public function testPreventsOverlappingActiveAppointmentsForSameStaffAndTenant(): void
    {
        $this->insertAppointment('booking-a', 100, 200);

        $this->expectException(PDOException::class);
        $this->insertAppointment('booking-b', 150, 250);
    }

    public function testCancelledAppointmentDoesNotBlockStaffAvailability(): void
    {
        $this->insertAppointment('booking-a', 100, 200, 'cancelled');
        $this->insertAppointment('booking-b', 150, 250);
        self::assertSame(2, (int) $this->database->query('SELECT COUNT(*) FROM appointments')->fetchColumn());
    }

    public function testAllowsSameStaffTimeInDifferentTenants(): void
    {
        $this->database->exec("INSERT INTO tenants (id, created_at) VALUES ('tenant-b', 1)");
        $this->insertAppointment('booking-a', 100, 200, 'confirmed', 'tenant-a');
        $this->insertAppointment('booking-b', 100, 200, 'confirmed', 'tenant-b');
        self::assertSame(2, (int) $this->database->query('SELECT COUNT(*) FROM appointments')->fetchColumn());
    }

    public function testAllowsOnlyOneOpenSessionPerTenantAndRegister(): void
    {
        $this->insertRegisterSession('session-a');

        $this->expectException(PDOException::class);
        $this->insertRegisterSession('session-b');
    }

    public function testMovementReferenceIsUniqueWithinSession(): void
    {
        $this->insertRegisterSession('session-a');
        $insert = $this->database->prepare(
            "INSERT INTO register_movements
             (tenant_id, id, session_id, reference, movement_type, amount_minor, currency, occurred_at, actor_id)
             VALUES ('tenant-a', :id, 'session-a', 'ref-1', 'cash_sale', 100, 'USD', 2, 'actor')"
        );
        $insert->execute(['id' => 'movement-a']);

        $this->expectException(PDOException::class);
        $insert->execute(['id' => 'movement-b']);
    }


    public function testMovementMustMatchOpenSessionCurrency(): void
    {
        $this->insertRegisterSession('session-a');
        $insert = $this->database->prepare(
            "INSERT INTO register_movements
             (tenant_id, id, session_id, reference, movement_type, amount_minor, currency, occurred_at, actor_id)
             VALUES ('tenant-a', 'movement-currency', 'session-a', 'ref-currency', 'cash_sale', 100, 'EUR', 2, 'actor')"
        );

        $this->expectException(PDOException::class);
        $insert->execute();
    }

    public function testMovementCannotBeAddedAfterSessionClose(): void
    {
        $this->insertRegisterSession('session-a');
        $this->database->exec(
            "UPDATE register_sessions
             SET closed_at = 10, closed_by = 'actor', counted_balance_minor = 0
             WHERE id = 'session-a'"
        );
        $insert = $this->database->prepare(
            "INSERT INTO register_movements
             (tenant_id, id, session_id, reference, movement_type, amount_minor, currency, occurred_at, actor_id)
             VALUES ('tenant-a', 'movement-closed', 'session-a', 'ref-closed', 'cash_sale', 100, 'USD', 2, 'actor')"
        );

        $this->expectException(PDOException::class);
        $insert->execute();
    }

    public function testMovementRowsAreImmutable(): void
    {
        $this->insertRegisterSession('session-a');
        $this->database->exec(
            "INSERT INTO register_movements
             (tenant_id, id, session_id, reference, movement_type, amount_minor, currency, occurred_at, actor_id)
             VALUES ('tenant-a', 'movement-immutable', 'session-a', 'ref-immutable', 'cash_sale', 100, 'USD', 2, 'actor')"
        );

        $this->expectException(PDOException::class);
        $this->database->exec(
            "UPDATE register_movements SET amount_minor = 200 WHERE id = 'movement-immutable'"
        );
    }

    public function testAuditEventsCannotBeDeleted(): void
    {
        $this->database->exec(
            "INSERT INTO audit_events
             (tenant_id, id, actor_id, event_type, subject_type, subject_id, occurred_at)
             VALUES ('tenant-a', 'event-a', 'actor', 'created', 'booking', 'booking-a', 1)"
        );

        try {
            $this->database->exec("DELETE FROM audit_events WHERE id = 'event-a'");
            self::fail('Audit delete should be rejected by the schema trigger.');
        } catch (PDOException) {
            self::assertSame(1, (int) $this->database->query('SELECT COUNT(*) FROM audit_events')->fetchColumn());
        }
    }


    public function testAuditEventsCannotBeUpdated(): void
    {
        $this->database->exec(
            "INSERT INTO audit_events
             (tenant_id, id, actor_id, event_type, subject_type, subject_id, occurred_at)
             VALUES ('tenant-a', 'event-update', 'actor', 'created', 'booking', 'booking-a', 1)"
        );

        $this->expectException(PDOException::class);
        $this->database->exec("UPDATE audit_events SET event_type = 'changed' WHERE id = 'event-update'");
    }

    private function insertAppointment(
        string $id,
        int $startsAt,
        int $endsAt,
        string $status = 'confirmed',
        string $tenantId = 'tenant-a',
    ): void {
        $statement = $this->database->prepare(
            "INSERT INTO appointments
             (tenant_id, id, customer_id, service_id, staff_id, starts_at, ends_at,
              price_minor, currency, status, created_at, updated_at)
             VALUES (:tenant, :id, :customer, :service, :staff, :starts, :ends,
                     1000, 'USD', :status, 1, 1)"
        );
        $statement->execute([
            'tenant' => $tenantId,
            'id' => $id,
            'customer' => 'customer-a',
            'service' => 'service-a',
            'staff' => 'staff-a',
            'starts' => $startsAt,
            'ends' => $endsAt,
            'status' => $status,
        ]);
    }

    private function insertRegisterSession(string $id): void
    {
        $statement = $this->database->prepare(
            "INSERT INTO register_sessions
             (tenant_id, id, register_id, opened_by, opened_at, opening_float_minor, currency)
             VALUES ('tenant-a', :id, 'register-a', 'actor', 1, 0, 'USD')"
        );
        $statement->execute(['id' => $id]);
    }
}
