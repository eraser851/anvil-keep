<?php

namespace App\Database;

use Illuminate\Database\Connection;
use InvalidArgumentException;
use JsonException;
use RuntimeException;

/**
 * The schema fingerprint: a description of the database layout that reads the
 * same on SQLite, MySQL 8 and MariaDB 11.8, and the SHA-256 hash of it.
 *
 * database/schema-fingerprint.json holds the expected description and hash.
 * A test migrates a fresh database on whichever engine the suite runs on and
 * compares it with that file, so a migration that builds a different layout
 * on one engine, or a change nobody wrote down, fails the suite. Regenerate
 * the file on purpose with "php artisan keep:schema:fingerprint --write".
 *
 * What it describes, per table (sorted by name; Laravel's migrations table is
 * left out): each column's name, kind of type, whether it can be empty and its
 * default; the primary key; the unique and the plain indexes as column lists;
 * the foreign keys with the table they point to and what happens on delete.
 *
 * What it leaves out, because the engines report it differently or not at
 * all: lengths, precision and signedness (SQLite keeps none of them), names of
 * indexes and constraints, collations, comments and column order.
 *
 * The rules that make the engines agree:
 * - Types become kinds: integer, boolean (tinyint(1)), decimal, float,
 *   string (char and varchar), text (any text and json), date, time, datetime
 *   (datetime and timestamp), binary. Anything else is kept as "other:" and
 *   its name, so it shows up instead of being guessed.
 * - Defaults lose one pair of quotes (SQLite and MariaDB quote, MySQL does
 *   not); "NULL" is no default; numbers lose a plus sign and trailing zeros.
 * - MySQL and MariaDB add an index of their own for a foreign key that has
 *   none, named like the constraint; SQLite does not. That index is left out.
 * - On delete, "no action" and "restrict" are one rule: the engines report an
 *   unspecified rule differently and enforce both the same way.
 *
 * Keep owns this class until the shared platform arrives in packages/ (plan
 * decision K1); the shared one is expected to replace it then.
 */
final class SchemaFingerprint
{
    /** Changes whenever a rule above changes, so the file is regenerated on purpose. */
    public const FORMAT = 1;

    /** Where the expected description is kept. */
    public static function path(): string
    {
        return database_path('schema-fingerprint.json');
    }

    /**
     * The description of a connection's live schema.
     *
     * @return array{format: int, tables: list<array<string, mixed>>}
     */
    public static function describe(Connection $connection): array
    {
        $engine = $connection->getDriverName();

        if (! in_array($engine, ['sqlite', 'mysql', 'mariadb'], true)) {
            throw new RuntimeException("The schema fingerprint reads SQLite, MySQL and MariaDB, not {$engine}.");
        }

        $schema = $connection->getSchemaBuilder();
        $prefix = (string) $connection->getTablePrefix();
        $skip = (string) (config('database.migrations.table') ?? 'migrations');
        $tables = [];

        foreach ($schema->getTables($schema->getCurrentSchemaListing()) as $table) {
            $name = self::unprefixed((string) $table['name'], $prefix);

            if ($name === $skip) {
                continue;
            }

            $tables[] = self::table(
                $engine,
                $name,
                $schema->getColumns($name),
                $schema->getIndexes($name),
                $schema->getForeignKeys($name),
                $prefix,
            );
        }

        usort($tables, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        return ['format' => self::FORMAT, 'tables' => $tables];
    }

    /**
     * One table, from the rows Laravel's schema inspection returns.
     *
     * @param  list<array<string, mixed>>  $columns
     * @param  list<array<string, mixed>>  $indexes
     * @param  list<array<string, mixed>>  $foreignKeys
     * @return array<string, mixed>
     */
    public static function table(string $engine, string $name, array $columns, array $indexes, array $foreignKeys, string $prefix = ''): array
    {
        $described = [];

        foreach ($columns as $column) {
            $kind = self::kind((string) ($column['type'] ?? ''), (string) ($column['type_name'] ?? ''));
            $described[] = [
                'name' => (string) $column['name'],
                'type' => $kind,
                'nullable' => (bool) $column['nullable'],
                'default' => self::defaultValue($column['default'] ?? null, $kind),
            ];
        }

        usort($described, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        $keys = [];
        $ownIndexes = [];

        foreach ($foreignKeys as $key) {
            $keyColumns = array_map('strval', $key['columns']);
            $keys[] = [
                'columns' => $keyColumns,
                'references' => self::unprefixed((string) $key['foreign_table'], $prefix),
                'references_columns' => array_map('strval', $key['foreign_columns']),
                'on_delete' => self::deleteRule((string) ($key['on_delete'] ?? '')),
            ];

            // MySQL and MariaDB name the index they add for a foreign key like the key.
            if ($engine !== 'sqlite' && ($key['name'] ?? '') !== '') {
                $ownIndexes[strtolower((string) $key['name'])] = $keyColumns;
            }
        }

        $primary = [];
        $unique = [];
        $plain = [];

        foreach ($indexes as $index) {
            $indexColumns = array_map('strval', $index['columns']);

            if ($index['primary'] ?? false) {
                $primary = $indexColumns;
            } elseif ($index['unique'] ?? false) {
                $unique[] = $indexColumns;
            } elseif (($ownIndexes[strtolower((string) ($index['name'] ?? ''))] ?? null) !== $indexColumns) {
                $plain[] = $indexColumns;
            }
        }

        return [
            'name' => $name,
            'columns' => $described,
            'primary_key' => $primary,
            'unique' => self::sorted($unique),
            'indexes' => self::sorted($plain),
            'foreign_keys' => self::sorted($keys),
        ];
    }

    /** The kind of a column type, the same on every engine. */
    public static function kind(string $type, string $typeName = ''): string
    {
        $type = strtolower(trim($type));
        $base = strtolower(trim($typeName !== '' ? $typeName : (string) preg_replace('/[\s(].*$/s', '', $type)));

        if (preg_match('/^tinyint\s*\(\s*1\s*\)/', $type) === 1 || in_array($base, ['bool', 'boolean'], true)) {
            return 'boolean';
        }

        return match ($base) {
            'tinyint', 'smallint', 'mediumint', 'int', 'integer', 'bigint' => 'integer',
            'decimal', 'numeric' => 'decimal',
            'float', 'double', 'real' => 'float',
            'char', 'varchar', 'enum' => 'string',
            'tinytext', 'text', 'mediumtext', 'longtext', 'json', 'clob' => 'text',
            'date' => 'date',
            'time' => 'time',
            'datetime', 'timestamp' => 'datetime',
            'binary', 'varbinary', 'blob', 'tinyblob', 'mediumblob', 'longblob' => 'binary',
            default => 'other:'.$base,
        };
    }

    /** A column default as text that reads the same on every engine, or null for none. */
    public static function defaultValue(mixed $default, string $kind): ?string
    {
        if ($default === null) {
            return null;
        }

        $value = trim((string) $default);
        $quoted = strlen($value) >= 2 && $value[0] === "'" && $value[-1] === "'";

        if ($quoted) {
            $value = str_replace("''", "'", substr($value, 1, -1));
        } elseif (strcasecmp($value, 'null') === 0) {
            return null;
        }

        if (in_array($kind, ['integer', 'decimal', 'float', 'boolean'], true) && is_numeric($value)) {
            $value = ltrim($value, '+');

            if (str_contains($value, '.')) {
                $value = rtrim(rtrim($value, '0'), '.');
            }

            return in_array($value, ['', '-0'], true) ? '0' : $value;
        }

        if (! $quoted && in_array($kind, ['date', 'time', 'datetime'], true)
            && preg_match('/^\(?\s*(current_timestamp|now)\s*(\(\s*\d*\s*\))?\s*\)?$/i', $value) === 1) {
            return 'CURRENT_TIMESTAMP';
        }

        return $value;
    }

    /** "no action" and "restrict" are one rule; the rest keep their lower-case names. */
    public static function deleteRule(string $rule): string
    {
        $rule = strtolower(trim($rule));

        return in_array($rule, ['', 'no action', 'restrict'], true) ? 'restrict' : $rule;
    }

    /**
     * The hash of a description: SHA-256 of its JSON with no spaces.
     *
     * @param  array<string, mixed>  $description
     */
    public static function hash(array $description): string
    {
        return hash('sha256', json_encode($description, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    /**
     * The expected-fingerprint file's text: the hash and the description,
     * indented with two spaces, ending with a new line.
     *
     * @param  array<string, mixed>  $description
     */
    public static function fileText(array $description): string
    {
        $json = json_encode(
            ['fingerprint' => self::hash($description), 'description' => $description],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        );

        return (string) preg_replace_callback('/^( {4})+/m', static fn (array $m): string => str_repeat('  ', intdiv(strlen($m[0]), 4)), $json)."\n";
    }

    /**
     * Read the expected-fingerprint file's text.
     *
     * @return array{fingerprint: string, description: array<string, mixed>}
     */
    public static function readFile(string $text): array
    {
        try {
            $data = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException('The file is not valid JSON: '.$e->getMessage(), 0, $e);
        }

        if (! is_array($data) || ! is_string($data['fingerprint'] ?? null) || ! is_array($data['description'] ?? null)) {
            throw new InvalidArgumentException('The file has no "fingerprint" and "description".');
        }

        if (self::hash($data['description']) !== $data['fingerprint']) {
            throw new InvalidArgumentException('The file\'s fingerprint does not match its description, so it was changed by hand.');
        }

        return ['fingerprint' => $data['fingerprint'], 'description' => $data['description']];
    }

    /**
     * What differs between two descriptions, one line each: "-" expected but
     * missing, "+" present but not expected, "~" changed.
     *
     * @param  array<string, mixed>  $expected
     * @param  array<string, mixed>  $actual
     * @return list<string>
     */
    public static function differences(array $expected, array $actual): array
    {
        $lines = [];
        $before = array_column($expected['tables'] ?? [], null, 'name');
        $after = array_column($actual['tables'] ?? [], null, 'name');

        if (($expected['format'] ?? null) !== ($actual['format'] ?? null)) {
            $lines[] = '~ description format: '.json_encode($expected['format'] ?? null).' -> '.json_encode($actual['format'] ?? null);
        }

        foreach (array_diff_key($before, $after) as $name => $table) {
            $lines[] = "- table {$name}";
        }

        foreach (array_diff_key($after, $before) as $name => $table) {
            $lines[] = "+ table {$name}";
        }

        foreach (array_intersect_key($before, $after) as $name => $table) {
            $old = array_column($table['columns'], null, 'name');
            $new = array_column($after[$name]['columns'], null, 'name');

            foreach (array_diff_key($old, $new) as $column => $info) {
                $lines[] = "- column {$name}.{$column} ({$info['type']})";
            }

            foreach (array_diff_key($new, $old) as $column => $info) {
                $lines[] = "+ column {$name}.{$column} ({$info['type']})";
            }

            foreach (array_intersect_key($old, $new) as $column => $info) {
                if ($info !== $new[$column]) {
                    $lines[] = "~ column {$name}.{$column}: ".json_encode($info).' -> '.json_encode($new[$column]);
                }
            }

            foreach (['primary_key', 'unique', 'indexes', 'foreign_keys'] as $part) {
                if ($table[$part] !== $after[$name][$part]) {
                    $lines[] = "~ {$part} of {$name}: ".json_encode($table[$part]).' -> '.json_encode($after[$name][$part]);
                }
            }
        }

        sort($lines);

        return $lines;
    }

    /**
     * @param  list<array<mixed>>  $lists
     * @return list<array<mixed>>
     */
    private static function sorted(array $lists): array
    {
        $keyed = [];

        foreach ($lists as $list) {
            $keyed[json_encode($list, JSON_THROW_ON_ERROR)] = $list;
        }

        ksort($keyed, SORT_STRING);

        return array_values($keyed);
    }

    private static function unprefixed(string $name, string $prefix): string
    {
        return $prefix !== '' && str_starts_with($name, $prefix) ? substr($name, strlen($prefix)) : $name;
    }
}
