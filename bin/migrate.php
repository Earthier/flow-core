<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    fwrite(STDERR, "The pdo_sqlite extension is required.\n");
    exit(1);
}

$databasePath = getenv('FLOW_CORE_DB');
if ($databasePath === false || trim($databasePath) === '' || $databasePath === ':memory:') {
    fwrite(STDERR, "Set FLOW_CORE_DB to a persistent SQLite database file path.\n");
    exit(1);
}

try {
    $database = new PDO('sqlite:' . $databasePath);
    $database->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $database->exec('PRAGMA foreign_keys = ON');
    $database->exec(
        'CREATE TABLE IF NOT EXISTS flow_core_migrations (
            version TEXT PRIMARY KEY,
            applied_at TEXT NOT NULL
        )'
    );

    $migrationDirectory = dirname(__DIR__) . '/adapters/sqlite/migrations';
    $migrationPaths = glob($migrationDirectory . '/*.sql') ?: [];
    sort($migrationPaths, SORT_STRING);

    if ($migrationPaths === []) {
        throw new RuntimeException('No SQLite migration files were found.');
    }

    $check = $database->prepare('SELECT 1 FROM flow_core_migrations WHERE version = :version');
    $record = $database->prepare(
        'INSERT INTO flow_core_migrations (version, applied_at)
         VALUES (:version, :applied_at)'
    );
    $appliedCount = 0;

    foreach ($migrationPaths as $migrationPath) {
        $version = basename($migrationPath, '.sql');
        $check->execute(['version' => $version]);
        if ($check->fetchColumn() !== false) {
            continue;
        }

        $migration = file_get_contents($migrationPath);
        if ($migration === false) {
            throw new RuntimeException("Could not read SQLite migration: {$version}.");
        }

        $database->beginTransaction();
        try {
            $database->exec($migration);
            $record->execute([
                'version' => $version,
                'applied_at' => (new DateTimeImmutable())->format(DateTimeInterface::ATOM),
            ]);
            $database->commit();
        } catch (Throwable $exception) {
            if ($database->inTransaction()) {
                $database->rollBack();
            }
            throw $exception;
        }

        ++$appliedCount;
        fwrite(STDOUT, "Applied Flow Core migration: {$version}\n");
    }

    if ($appliedCount === 0) {
        fwrite(STDOUT, "Flow Core schema is already up to date.\n");
    } else {
        fwrite(STDOUT, "Applied {$appliedCount} Flow Core migration(s).\n");
    }
} catch (Throwable $exception) {
    fwrite(STDERR, 'Flow Core migration failed: ' . $exception->getMessage() . "\n");
    exit(1);
}
