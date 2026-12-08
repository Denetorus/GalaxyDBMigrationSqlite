<?php
declare(strict_types=1);

namespace Galaxy\DBMigrationSqlite;

use Galaxy\DBMigration\SchemaPlanner;
use InvalidArgumentException;
use PDO;

/** @internal */
final class SqliteSchema
{

    public static function parseTables(string $schema): array
    {

        $tables = SchemaPlanner::parseSchemaDefinition($schema);
        $names = array_keys($tables);
        foreach ($tables as $table) {
            $names = [...$names, ...array_keys($table['indexes'] ?? [])];
        }

        $names = array_map('strtolower', $names);
        if (count($names) !== count(array_unique($names))) {
            throw new InvalidArgumentException('SQLite table and index names must be distinct.');
        }
        foreach ($names as $name) {
            if (str_starts_with($name, 'sqlite_') || str_starts_with($name, 'galaxy_migration_')) {
                throw new InvalidArgumentException('Reserved SQLite name: ' . $name);
            }
        }
        return $tables;

    }

    public static function buildDiffSql(?string $previous, string $next): array
    {

        $old = $previous === null ? [] : self::parseTables($previous);
        $tables = self::parseTables($next);
        $sql = [];
        foreach (SchemaPlanner::buildSchemaDiffOperations($previous, $next) as $operation) {

            $table = $operation['table'];
            switch ($operation['kind']) {
                case 'createTable':
                    $sql[] = self::buildCreateTableSql($table, $tables[$table]);
                    break;
                case 'addColumn':
                    $sql[] = 'ALTER TABLE main.' . self::quote($table) . ' ADD COLUMN '
                        . self::buildColumnSql($operation['name'], $operation['options'], false);
                    break;
                case 'createIndex':
                    $sql[] = 'CREATE INDEX main.' . self::quote($operation['name']) . ' ON ' . self::quote($table)
                        . ' (' . self::quoteList($operation['columns']) . ')';
                    break;
                default:
                    if (isset($old[$table])) {
                        throw new InvalidArgumentException('SQLite constraints can only be defined on new tables.');
                    }
            }

        }
        return $sql;

    }

    private static function buildCreateTableSql(string $name, array $table): string
    {

        $columns = [];
        $primary = $table['primaryKey'] ?? [];
        $generated = false;
        foreach ($table['columns'] as $column => $options) {
            $identity = isset($options['generated']) && $primary === [$column];
            $columns[] = self::buildColumnSql($column, $options, $identity);
            $generated = $generated || $identity;
        }
        if (!$generated && $primary !== []) {
            $columns[] = 'PRIMARY KEY (' . self::quoteList($primary) . ')';
        }

        foreach ($table['uniqueKeys'] ?? [] as $key => $fields) {
            $columns[] = 'CONSTRAINT ' . self::quote($key) . ' UNIQUE (' . self::quoteList($fields) . ')';
        }
        foreach ($table['foreignKeys'] ?? [] as $key => $foreign) {
            $columns[] = 'CONSTRAINT ' . self::quote($key) . ' FOREIGN KEY (' . self::quoteList($foreign['columns'])
                . ') REFERENCES ' . self::quote($foreign['references']['table'])
                . ' (' . self::quoteList($foreign['references']['columns']) . ') ON DELETE '
                . ($foreign['onDelete'] === 'setNull' ? 'SET NULL' : 'RESTRICT');
        }
        foreach ($table['checks'] ?? [] as $key => $check) {

            $expression = match ($check['operator']) {
                'isNull' => 'IS NULL',
                'isNotNull' => 'IS NOT NULL',
                'in' => 'IN (' . implode(', ', array_map(self::formatLiteral(...), $check['value'])) . ')',
                default => $check['operator'] . ' ' . self::formatLiteral($check['value']),
            };
            $columns[] = 'CONSTRAINT ' . self::quote($key) . ' CHECK (' . self::quote($check['column'])
                . ' ' . $expression . ')';

        }
        return 'CREATE TABLE ' . self::quote($name) . ' (' . implode(', ', $columns) . ')';

    }

    private static function buildColumnSql(string $name, array $options, bool $identity): string
    {

        if (isset($options['generated']) && !$identity) {
            throw new InvalidArgumentException('A SQLite sequence requires a single-column primary key.');
        }
        $column = self::quote($name);
        $type = match ($options['type']) {
            'integer', 'boolean' => 'INTEGER',
            'string', 'date', 'localDateTime', 'instant', 'json' => 'TEXT',
            'binary' => 'BLOB',
            default => throw new InvalidArgumentException('Unsupported SQLite column type: ' . $options['type']),
        };
        $sql = $column . ' ' . $type . ($identity ? ' PRIMARY KEY AUTOINCREMENT' : '');
        if (!$options['nullable']) {
            $sql .= ' NOT NULL';
        }
        if (isset($options['default'])) {
            $sql .= ' DEFAULT ' . (is_array($options['default']) ? 'CURRENT_TIMESTAMP' : self::formatLiteral($options['default']));
        }

        $check = match ($options['type']) {
            'integer' => match ($options['bits']) {
                16 => $column . ' BETWEEN -32768 AND 32767',
                32 => $column . ' BETWEEN -2147483648 AND 2147483647',
                default => null,
            },
            'string' => isset($options['length']) ? 'length(' . $column . ') <= ' . $options['length'] : null,
            'boolean' => $column . ' IN (0, 1)',
            'json' => 'json_valid(' . $column . ') OR ' . $column . ' IS NULL',
            default => null,
        };
        $format = 'typeof(' . $column . ") = '" . strtolower($type) . "'";
        $constraint = $check === null ? $format : '(' . $format . ' AND (' . $check . '))';
        return $sql . ' CHECK (' . $column . ' IS NULL OR ' . $constraint . ')';

    }

    public static function readCatalog(PDO $connection, array $names): array
    {

        if ($names === []) {
            return [];
        }
        $parameters = implode(', ', array_fill(0, count($names), '?'));
        $query = $connection->prepare(
            'SELECT type, name, tbl_name, sql FROM main.sqlite_schema WHERE sql IS NOT NULL AND '
            . '(tbl_name COLLATE NOCASE IN (' . $parameters . ') OR name COLLATE NOCASE IN (' . $parameters . ')) '
            . 'ORDER BY type, name'
        );
        $query->execute([...$names, ...$names]);
        return $query->fetchAll(PDO::FETCH_ASSOC);

    }

    private static function formatLiteral(bool|int|string $value): string
    {
        return is_string($value) ? "'" . str_replace("'", "''", $value) . "'" : (string) (int) $value;
    }

    private static function quoteList(array $names): string
    {
        return implode(', ', array_map(self::quote(...), $names));
    }

    private static function quote(string $name): string
    {
        return '"' . str_replace('"', '""', $name) . '"';
    }

}
