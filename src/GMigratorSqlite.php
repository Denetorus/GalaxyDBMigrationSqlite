<?php
declare(strict_types=1);

namespace Galaxy\DBMigrationSqlite;

use Galaxy\DBMigration\GMigrator;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

final class GMigratorSqlite extends GMigrator
{

    public function __construct(
        private readonly PDO $connection,
        ?string $migrationsDirectory = null,
        ?string $targetSchemaFile = null,
        ?string $baseSchemaFile = null,
    ) {

        parent::__construct($migrationsDirectory, $targetSchemaFile, $baseSchemaFile);
        if ($connection->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite' || $connection->inTransaction()) {
            throw new InvalidArgumentException('An idle PDO SQLite connection is required.');
        }

        $connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $connection->exec('PRAGMA foreign_keys = ON');
        if ((int) $connection->query('PRAGMA foreign_keys')->fetchColumn() !== 1) {
            throw new RuntimeException('Cannot enable SQLite foreign keys.');
        }

    }

    public static function buildSchemaDiffSql(?string $previous, string $next): array
    {
        return SqliteSchema::buildDiffSql($previous, $next);
    }

    public static function buildMigrationPlan(string $previous, string $next, string $migration): array
    {
        throw new InvalidArgumentException('Explicit migration operations are outside the supported SQLite subset.');
    }

    public function readStoredSchema(): ?array
    {

        $state = $this->readSchemaState();
        if ($state === null) {
            return null;
        }
        unset($state['catalog']);
        return $state;

    }

    public function readDatabaseSchema(?array $scope = null): string
    {

        return $this->runTransaction(false, function () use ($scope): string {

            $state = $this->readSchemaState();
            $tables = $this->validatePhysicalSchema($state);
            $scope ??= array_keys($tables);
            foreach ($scope as $name) {
                if (!isset($tables[$name]) && SqliteSchema::readCatalog($this->connection, [$name]) !== []) {
                    throw new RuntimeException('Cannot export an unmanaged SQLite table: ' . $name);
                }
            }
            return json_encode(['tables' => (object) array_intersect_key($tables, array_flip($scope))], JSON_THROW_ON_ERROR);

        });

    }

    public function registerDatabaseSchema(string $config, string $expectedHash): bool
    {

        if (!hash_equals(hash('sha256', $config), $expectedHash)) {
            throw new InvalidArgumentException('Unexpected schema SHA-256.');
        }

        return $this->runTransaction(true, function () use ($config, $expectedHash): bool {

            $state = $this->readSchemaState();
            if ($state !== null) {
                $this->validatePhysicalSchema($state);
                if (hash_equals($state['sha256'], $expectedHash)) {
                    return false;
                }
                throw new RuntimeException('The database already has a registered schema.');
            }

            $tables = SqliteSchema::parseTables($config);
            $scratch = new PDO('sqlite::memory:');
            foreach (self::buildSchemaDiffSql(null, $config) as $sql) {
                $scratch->exec($sql);
            }
            if (SqliteSchema::readCatalog($scratch, array_keys($tables))
                !== SqliteSchema::readCatalog($this->connection, array_keys($tables))) {
                throw new RuntimeException('The database does not match the generated SQLite schema.');
            }

            $this->createMetadataTables();
            $this->writeStoredSchema($config, 1);
            return true;

        });

    }

    protected function validateMigrationQueue(array $queue, ?string &$projectedSchema = null): array
    {

        [$status, $projectedSchema] = $this->runTransaction(false, function () use ($queue): array {

            $state = $this->readSchemaState();
            $tables = $this->validatePhysicalSchema($state);
            $journal = $this->readMigrationJournal();
            $remaining = $journal;
            $last = $journal === [] ? '' : end($journal)['time'];
            $projected = $state['config'] ?? null;
            $applied = [];
            $pending = [];

            foreach ($queue as $file) {

                $identity = $file['identity'];
                $id = $identity['id'];
                if (isset($journal[$id])) {
                    $this->validateJournalEntry($file, $journal[$id]);
                    unset($remaining[$id]);
                    $applied[] = $id;
                    continue;
                }

                if (strcmp($identity['time'], $last) <= 0) {
                    throw new RuntimeException('Migration is out of UTC order: ' . $id);
                }
                $this->buildFileSql($file, $projected);
                $scope = SqliteSchema::parseTables($file['schema']);
                $this->validateRelationNames($scope, $tables);
                $projected = $file['schema'];
                $pending[] = $id;

            }

            if ($remaining !== []) {
                throw new RuntimeException('Applied migration files are missing: ' . implode(', ', array_keys($remaining)));
            }
            return [[
                'version' => $state['version'] ?? null,
                'sha256' => $state['sha256'] ?? null,
                'physicalSchema' => 'matches',
                'applied' => $applied,
                'pending' => $pending,
            ], $projected];

        });
        return $status;

    }

    protected function executeMigration(array $file): array
    {

        return $this->runTransaction(true, function () use ($file): array {

            $identity = $file['identity'];
            $id = $identity['id'];
            $state = $this->readSchemaState();
            $tables = $this->validatePhysicalSchema($state);
            $journal = $this->readMigrationJournal();
            if (isset($journal[$id])) {
                $this->validateJournalEntry($file, $journal[$id]);
                return ['id' => $id, 'applied' => false];
            }
            if ($journal !== [] && strcmp($identity['time'], end($journal)['time']) <= 0) {
                throw new RuntimeException('Migration is out of UTC order: ' . $id);
            }

            $sql = $this->buildFileSql($file, $state['config'] ?? null);
            $target = SqliteSchema::parseTables($file['schema']);
            $this->validateRelationNames($target, $tables);
            foreach ($sql as $statement) {
                $this->connection->exec($statement);
            }

            $this->createMetadataTables();
            $version = ($state['version'] ?? 0) + 1;
            $this->writeStoredSchema($file['schema'], $version);
            $this->connection->prepare('INSERT INTO main.galaxy_migration_journal VALUES (?, ?, ?)')
                ->execute([$id, $identity['time'], $identity['sha256']]);
            return ['id' => $id, 'applied' => true, 'version' => $version];

        });

    }

    private function buildFileSql(array $file, ?string $current): array
    {

        $base = $current === null ? null : hash('sha256', $current);
        if ($file['base'] !== $base) {
            throw new RuntimeException('Unexpected base SHA-256 for migration: ' . $file['identity']['id']);
        }
        if ($file['schema'] === null || $file['operations'] !== null || $file['confirmation'] !== null) {
            throw new InvalidArgumentException('Only additive schema migration files are supported.');
        }
        $sql = self::buildSchemaDiffSql($current, $file['schema']);
        if ($sql === []) {
            throw new InvalidArgumentException('A migration must change the schema.');
        }
        return $sql;

    }

    private function validateJournalEntry(array $file, array $entry): void
    {
        if ($entry['time'] !== $file['identity']['time'] || !hash_equals($entry['sha256'], $file['identity']['sha256'])) {
            throw new RuntimeException('Applied migration file differs from journal: ' . $file['identity']['id']);
        }
    }

    private function validateRelationNames(array $target, array $existing): void
    {

        $names = array_keys(array_diff_key($target, $existing));
        foreach ($target as $table => $definition) {
            $indexes = array_diff_key($definition['indexes'] ?? [], $existing[$table]['indexes'] ?? []);
            $names = [...$names, ...array_keys($indexes)];
        }
        $catalog = SqliteSchema::readCatalog($this->connection, $names);
        if ($catalog !== []) {
            throw new RuntimeException('SQLite object already exists: ' . $catalog[0]['name']);
        }

    }

    private function validatePhysicalSchema(?array $state): array
    {

        if ($state === null) {
            return [];
        }
        $tables = SqliteSchema::parseTables($state['config']);
        if (!hash_equals($state['catalog'], $this->hashCatalog(array_keys($tables)))) {
            throw new RuntimeException('Physical SQLite schema differs from the recorded schema.');
        }
        return $tables;

    }

    private function hashCatalog(array $tables): string
    {
        return hash('sha256', json_encode(SqliteSchema::readCatalog($this->connection, $tables), JSON_THROW_ON_ERROR));
    }

    private function readSchemaState(): ?array
    {

        $catalog = SqliteSchema::readCatalog($this->connection, ['galaxy_migration_state', 'galaxy_migration_journal']);
        if ($catalog === []) {
            return null;
        }
        $state = $this->connection->query(
            'SELECT version, config, sha256, catalog FROM main.galaxy_migration_state WHERE id = 1'
        )->fetch(PDO::FETCH_ASSOC);
        if (count($catalog) !== 2 || $state === false || !hash_equals($state['sha256'], hash('sha256', $state['config']))) {
            throw new RuntimeException('Invalid SQLite migration metadata.');
        }
        $state['version'] = (int) $state['version'];
        return $state;

    }

    private function readMigrationJournal(): array
    {

        if (SqliteSchema::readCatalog($this->connection, ['galaxy_migration_journal']) === []) {
            return [];
        }
        return $this->connection->query('SELECT id, time, sha256 FROM main.galaxy_migration_journal ORDER BY time')
            ->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);

    }

    private function createMetadataTables(): void
    {

        $this->connection->exec(
            'CREATE TABLE IF NOT EXISTS galaxy_migration_state (id INTEGER PRIMARY KEY CHECK (id = 1), '
            . 'version INTEGER NOT NULL, config TEXT NOT NULL, sha256 TEXT NOT NULL, catalog TEXT NOT NULL)'
        );
        $this->connection->exec(
            'CREATE TABLE IF NOT EXISTS galaxy_migration_journal (id TEXT PRIMARY KEY NOT NULL, '
            . 'time TEXT NOT NULL UNIQUE, sha256 TEXT NOT NULL)'
        );

    }

    private function writeStoredSchema(string $config, int $version): void
    {

        $this->connection->prepare(
            'INSERT INTO main.galaxy_migration_state VALUES (1, ?, ?, ?, ?) ON CONFLICT(id) DO UPDATE SET '
            . 'version = excluded.version, config = excluded.config, sha256 = excluded.sha256, catalog = excluded.catalog'
        )->execute([$version, $config, hash('sha256', $config), $this->hashCatalog(array_keys(SqliteSchema::parseTables($config)))]);

    }

    private function runTransaction(bool $write, callable $run): mixed
    {

        if ($this->connection->inTransaction()) {
            throw new RuntimeException('SQLite migrations require ownership of the transaction.');
        }
        $this->connection->exec($write ? 'BEGIN IMMEDIATE' : 'BEGIN');
        try {
            $result = $run();
            $this->connection->exec('COMMIT');
            return $result;
        } catch (Throwable $error) {
            $this->connection->exec('ROLLBACK');
            throw $error;
        }

    }

}
