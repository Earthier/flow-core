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

    $version = '001_initial_schema';
    $check = $database->prepare('SELECT 1 FROM flow_core_migrations WHERE version = :version');
    $check->execute(['version' => $version]);
    if ($check->fetchColumn() !== false) {
        fwrite(STDOUT, "Flow Core schema is already up to date.\n");
        exit(0);
    }

    $migrationPath = dirname(__DIR__) . '/adapters/sqlite/migrations/' . $version . '.sql';
    $migration = file_get_contents($migrationPath);
    if ($migration === false) {
        throw new RuntimeException('Could not read the initial SQLite migration.');
    }

    $database->beginTransaction();
    try {
        $database->exec($migration);
        $record = $database->prepare(
            'INSERT INTO flow_core_migrations (version, applied_at)
             VALUES (:version, :applied_at)'
        );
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

    fwrite(STDOUT, "Applied Flow Core migration: {$version}\n");
} catch (Throwable $exception) {
    fwrite(STDERR, 'Flow Core migration failed: ' . $exception->getMessage() . "\n");
    exit(1);
}
