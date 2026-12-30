<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Tests\Adapters\Sqlite;

use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SqliteMigrationCommandTest extends TestCase
{
    public function testMigrationCommandAppliesAllSchemaMigrationsOnceAndIsRepeatSafe(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('PDO SQLite driver is not installed.');
        }
        if (!function_exists('proc_open')) {
            self::markTestSkipped('proc_open is unavailable.');
        }

        $directory = sys_get_temp_dir() . '/flow-core-migrate-' . bin2hex(random_bytes(8));
        if (!mkdir($directory, 0700) && !is_dir($directory)) {
            throw new RuntimeException('Could not create temporary migration test directory.');
        }

        $databasePath = $directory . '/flow-core.sqlite';
        $projectRoot = dirname(__DIR__, 3);
        $scriptPath = $projectRoot . '/bin/migrate.php';
        $migrationPaths = glob($projectRoot . '/adapters/sqlite/migrations/*.sql') ?: [];
        sort($migrationPaths, SORT_STRING);
        self::assertNotEmpty($migrationPaths, 'At least one SQLite migration must exist.');

        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($scriptPath);
        $environment = getenv();
        if (!is_array($environment)) {
            $environment = [];
        }
        $environment['FLOW_CORE_DB'] = $databasePath;

        try {
            [$firstCode, $firstOutput] = $this->runCommand($command, $environment);
            self::assertSame(0, $firstCode, $firstOutput);
            self::assertStringContainsString('Applied Flow Core migration', $firstOutput);

            [$secondCode, $secondOutput] = $this->runCommand($command, $environment);
            self::assertSame(0, $secondCode, $secondOutput);
            self::assertStringContainsString('already up to date', $secondOutput);

            $database = new PDO('sqlite:' . $databasePath);
            $count = $database->query('SELECT COUNT(*) FROM flow_core_migrations')->fetchColumn();
            self::assertSame(count($migrationPaths), (int) $count);
            self::assertSame(0, (int) $database->query('SELECT COUNT(*) FROM tenants')->fetchColumn());
        } finally {
            if (is_file($databasePath)) {
                unlink($databasePath);
            }
            rmdir($directory);
        }
    }

    /** @param array<string, string> $environment @return array{int, string} */
    private function runCommand(string $command, array $environment): array
    {
        $process = proc_open(
            $command,
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $environment
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start migration command.');
        }

        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        return [$exitCode, (string) $stdout . (string) $stderr];
    }
}
