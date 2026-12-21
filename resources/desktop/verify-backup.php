<?php

/*
 * Checks that a file chosen for restoring is a sound WaslaPOS database before it replaces the device's data:
 * a readable SQLite file that passes its own check and holds the store's tables.
 */
try {
    $database = new PDO('sqlite:'.$argv[1], options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]);
    if ($database->query('PRAGMA quick_check')->fetchColumn() !== 'ok') {
        throw new RuntimeException('damaged');
    }
    $tables = $database->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
    foreach (['migrations', 'tenants', 'users', 'products', 'orders'] as $table) {
        if (! in_array($table, $tables, true)) {
            throw new RuntimeException('not a store database');
        }
    }
    if ((int) $database->query('SELECT COUNT(*) FROM tenants')->fetchColumn() < 1) {
        throw new RuntimeException('empty');
    }
} catch (Throwable $exception) {
    fwrite(STDERR, 'هذا الملف ليس نسخة احتياطية صالحة من WaslaPOS ('.$exception->getMessage().').');
    exit(1);
}

echo 'ok';
