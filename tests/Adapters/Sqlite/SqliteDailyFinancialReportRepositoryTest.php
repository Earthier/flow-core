<?php

declare(strict_types=1);

namespace BridgeWork\\FlowCore\\Tests\\Adapters\\Sqlite;

use BridgeWork\\FlowCore\\Adapters\\Sqlite\\SqliteDailyFinancialReportRepository;
use PDO;
use PHPUnit\\Framework\\TestCase;
use RuntimeException;

final class SqliteDailyFinancialReportRepositoryTest extends TestCase
{
    private PDO $database;
    private SqliteDailyFinancialReportRepository $reports;

    protected function setUp(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('PDO SQLite driver is not installed.');
        }
        $this->database = new PDO('sqlite::memory:');
        $this->database->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $path = dirname(__DIR__, 3) . '/adapters/sqlite/migrations/001_initial_schema.sql';
        $sql = file_get_contents($path);
        if ($sql === false) throw new RuntimeException('Could not read SQLite migration.');
        $this->database->exec($sql);
        $this->database->exec("INSERT INTO tenants (id, created_at) VALUES ('tenant-a', 1), ('tenant-b', 1)");
        $this->database->exec("INSERT INTO appointments (tenant_id,id,customer_id,service_id,starts_at,ends_at,price_minor,currency,status,created_at,updated_at) VALUES ('tenant-a','appointment-a','customer-a','service-a',1,2,1000,'EGP','completed',1,1),('tenant-b','appointment-b','customer-b','service-b',1,2,1000,'USD','completed',1,1)");
        $this->database->exec("INSERT INTO visits (tenant_id,id,appointment_id,customer_id,status,checked_in_at,version,created_at,updated_at) VALUES ('tenant-a','visit-a','appointment-a','customer-a','checked_in',1,1,1,1),('tenant-b','visit-b','appointment-b','customer-b','checked_in',1,1,1,1)");
        $this->database->exec("INSERT INTO captured_payments (tenant_id,id,visit_id,reference,amount_minor,currency,method,captured_at,actor_id) VALUES ('tenant-a','pay-a','visit-a','ref-a',10000,'EGP','cash',1000000,'cashier-a'),('tenant-a','pay-b','visit-a','ref-b',5000,'USD','card',2000000,'cashier-a'),('tenant-b','pay-c','visit-b','ref-c',9000,'USD','card',1000000,'cashier-b')");
        $this->database->exec("INSERT INTO refunds (tenant_id,id,payment_id,amount_minor,currency,refunded_at,actor_id,reason) VALUES ('tenant-a','refund-a','pay-a',2000,'EGP',3000000,'cashier-a','Customer refund')");
        $this->reports = new SqliteDailyFinancialReportRepository($this->database);
    }

    public function testSummarizesPaymentsAndRefundsWithinExclusiveUtcRangeAndTenant(): void
    {
        $result = $this->reports->summarize('tenant-a', 1000000, 3000000);
        self::assertSame([
            ['currency' => 'EGP', 'method' => 'cash', 'total_minor' => 10000, 'count' => 1],
            ['currency' => 'USD', 'method' => 'card', 'total_minor' => 5000, 'count' => 1],
        ], $result['payments']);
        self::assertSame([
            ['currency' => 'EGP', 'total_minor' => 2000, 'count' => 1],
        ], $result['refunds']);
    }

    public function testDoesNotIncludeRecordsAtExclusiveEndOrAnotherTenant(): void
    {
        $result = $this->reports->summarize('tenant-a', 1000000, 2000000);
        self::assertCount(1, $result['payments']);
        self::assertSame('EGP', $result['payments'][0]['currency']);
        self::assertSame([], $result['refunds']);
    }

    public function testReturnsEmptySummaryWhenDayHasNoFinancialActivity(): void
    {
        self::assertSame(['payments' => [], 'refunds' => []], $this->reports->summarize('tenant-a', 9000000, 10000000));
    }
}
