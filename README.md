# GalaxyDBMigrationSqlite

[Русская версия](README.ru.md)

SQLite implementation of GalaxyDBMigration. Requires PHP 8.4 with PDO SQLite and
`denetorus/galaxy-db-migration:^0.2.0`. MIT © 2026 Mylnikov Denis.

Keep the schema file beside the migration directory. Keep the database on a local disk.

```php
use Galaxy\DBMigrationSqlite\GMigratorSqlite;

$migrator = new GMigratorSqlite(
    new PDO('sqlite:' . __DIR__ . '/jobs.sqlite'),
    __DIR__ . '/migrations',
    __DIR__ . '/schema.json',
);

// Generate and review the file once.
$file = $migrator->createMigration('initial');

// Apply pending files. This command can be run again.
$results = $migrator->executeMigrations();
```

Each file runs in one transaction. The database keeps the latest successful schema and the SHA-256 journal.
This implementation supports creating tables with keys and constraints, including `CHECK IN`,
and adding columns and indexes.
An added required column on a populated table needs a SQLite-compatible default.
Explicit operations, constraint changes on existing tables and arbitrary SQLite schema import are outside this subset.
Registration requires a physical schema matching the generated SQLite DDL.
Schema export returns the expanded managed schema after validating the SQLite catalog against the recorded fingerprint.

Run the isolated, file-backed acceptance checks with `composer test` after installing the dependencies.
