<?php
declare(strict_types=1);

use Galaxy\DBMigrationSqlite\GMigratorSqlite;

if (isset($argv[1])) {
    require $argv[1];
    require_once __DIR__ . '/../src/SqliteSchema.php';
    require_once __DIR__ . '/../src/GMigratorSqlite.php';
} else {
    require __DIR__ . '/../vendor/autoload.php';
}

$directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'galaxy-sqlite-' . bin2hex(random_bytes(8));
mkdir($directory);
mkdir($directory . '/migrations');
$schema = $directory . '/schema.json';
$db = new PDO('sqlite:' . $directory . '/acceptance.sqlite');
$test = static function (bool $valid, string $message): void {
    if (!$valid) {
        throw new RuntimeException($message);
    }
    echo "PASS: $message\n";
};
$definition = [
    'tables' => [
        'projects' => ['columns' => ['id' => ['type' => 'integer']], 'primaryKey' => ['id']],
        'jobs' => [
            'columns' => [
                'id' => ['type' => 'integer', 'generated' => 'sequence'],
                'project_id' => ['type' => 'integer'],
                'state' => ['type' => 'string', 'length' => 20, 'default' => 'pending'],
                'flag' => ['type' => 'boolean', 'default' => true],
            ],
            'primaryKey' => ['id'],
            'foreignKeys' => [
                'jobs_project_fk' => ['columns' => ['project_id'], 'references' => ['table' => 'projects', 'columns' => ['id']]],
            ],
            'indexes' => ['jobs_state_id' => ['state', 'id']],
            'checks' => [
                'jobs_state_ck' => ['column' => 'state', 'operator' => 'in', 'value' => ['pending', "it's, ready"]],
                'jobs_project_ck' => ['column' => 'project_id', 'operator' => 'in', 'value' => [1, 2]],
                'jobs_positive_ck' => ['column' => 'project_id', 'operator' => '>', 'value' => 0],
                'jobs_flag_ck' => ['column' => 'flag', 'operator' => 'in', 'value' => [true]],
            ],
        ],
    ],
];
file_put_contents($schema, json_encode($definition, JSON_THROW_ON_ERROR));
$migrator = new GMigratorSqlite($db, $directory . '/migrations', $schema);
$first = $migrator->createMigration('initial');
$test($migrator->executeMigrations()[0]['applied'], 'Created tables from schema.json');
$test($migrator->readDatabaseSchema(['projects', 'jobs']) !== '{"tables":{}}', 'Verified SQLite catalog');
$test($migrator->buildNextMigrationPlan()['sql'] === [], 'No remaining changes');
$test(!$migrator->executeMigrations()[0]['applied'], 'Second execution skips applied file');
$extraCheck = $definition;
$extraCheck['tables']['jobs']['checks']['jobs_other_ck'] = ['column' => 'state', 'operator' => 'in', 'value' => ['pending']];
try {
    GMigratorSqlite::buildSchemaDiffSql(
        json_encode($definition, JSON_THROW_ON_ERROR),
        json_encode($extraCheck, JSON_THROW_ON_ERROR),
    );
    throw new RuntimeException('Expected an unsupported CHECK addition on an existing table');
} catch (InvalidArgumentException $error) {
    $test(str_contains($error->getMessage(), 'new tables'), 'SQLite rejects adding CHECK on an existing table');
}

$db->exec('INSERT INTO projects VALUES (1)');
$db->exec('INSERT INTO jobs (project_id) VALUES (1)');
$insert = $db->prepare('INSERT INTO jobs (project_id, state) VALUES (1, ?)');
$insert->execute(["it's, ready"]);
$test($db->query('SELECT state FROM jobs WHERE id = 2')->fetchColumn() === "it's, ready", 'CHECK IN quotes');
try {
    $insert->execute(['unexpected']);
    throw new RuntimeException('Expected CHECK IN failure');
} catch (PDOException $error) {
    $test(str_contains($error->getMessage(), 'jobs_state_ck'), 'CHECK IN rejects a value outside the list');
}
try {
    $db->exec('INSERT INTO jobs (project_id, flag) VALUES (1, 0)');
    throw new RuntimeException('Expected boolean singleton CHECK IN failure');
} catch (PDOException $error) {
    $test(str_contains($error->getMessage(), 'jobs_flag_ck'), 'Boolean singleton CHECK IN is enforced');
}
try {
    $db->exec('INSERT INTO jobs (project_id) VALUES (2)');
    throw new RuntimeException('Expected foreign key failure');
} catch (PDOException) {
    $test(true, 'Foreign key is enforced');
}

$definition['tables']['jobs']['columns']['detail'] = ['type' => 'string', 'nullable' => true];
$definition['tables']['jobs']['indexes']['jobs_project_id'] = ['project_id'];
file_put_contents($schema, json_encode($definition, JSON_THROW_ON_ERROR));
$migrator->createMigration('job_details');
$test($migrator->executeMigrations()[1]['applied'], 'Added column and index');
$test($db->query('SELECT state FROM jobs WHERE id = 1')->fetchColumn() === 'pending', 'Existing row preserved');
$stored = $migrator->readStoredSchema();

$definition['tables']['jobs']['columns']['temporary'] = ['type' => 'string', 'nullable' => true];
$definition['tables']['jobs']['columns']['required'] = ['type' => 'string'];
file_put_contents($schema, json_encode($definition, JSON_THROW_ON_ERROR));
$migrator->createMigration('rollback_test');
try {
    $migrator->executeMigrations();
    throw new RuntimeException('Expected NOT NULL failure');
} catch (PDOException) {
    $test(true, 'Failed after a valid ALTER TABLE statement');
}
$columns = $db->query('PRAGMA table_info(jobs)')->fetchAll(PDO::FETCH_COLUMN, 1);
$test(!in_array('temporary', $columns, true), 'Earlier DDL rolled back');
$test($migrator->readStoredSchema() === $stored, 'Stored schema unchanged');
$test((int) $db->query('SELECT COUNT(*) FROM galaxy_migration_journal')->fetchColumn() === 2, 'Journal unchanged');
$test($db->query('SELECT state FROM jobs WHERE id = 1')->fetchColumn() === 'pending', 'Existing data unchanged');

file_put_contents($first, "\n", FILE_APPEND);
try {
    $migrator->getMigrationQueueStatus();
    throw new RuntimeException('Expected changed-file failure');
} catch (RuntimeException $error) {
    $test(str_contains($error->getMessage(), 'differs from journal'), 'Modified applied file rejected');
}
