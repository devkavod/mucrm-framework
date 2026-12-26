<?php

namespace MUCRM\engine\schema\grammars;

use MUCRM\engine\schema\blueprint;
use MUCRM\engine\schema\builder_exception;
use MUCRM\engine\schema\column_definition;
use MUCRM\engine\schema\foreign_key_definition;

/**
 * Writes the PostgreSQL SQL that creates and changes tables.
 *
 * unsigned() has no effect, because PostgreSQL does not have it. virtual_as, set, after, first, before
 * and use_current_on_update throw an error. stored_as becomes GENERATED ALWAYS AS (...) STORED.
 */
final class postgresql_grammar extends grammar
{
    public function wrap(string $value): string
    {
        return '"' . str_replace('"', '""', $value) . '"';
    }

    /** SQL that creates the table, with its indexes and foreign keys. */
    protected function compile_create(blueprint $blueprint): array
    {
        $segments = [];

        foreach ($blueprint->columns as $column) {
            $segments[] = $this->compile_column_definition($column);
        }

        foreach ($blueprint->indexes as $index) {
            if ($index['type'] === 'primary') {
                $segments[] = 'CONSTRAINT ' . $this->wrap($index['name'] ?? $this->index_name($blueprint, $index['columns'], 'primary'))
                    . ' PRIMARY KEY (' . $this->column_list($index['columns']) . ')';
            }
        }

        $sql = 'CREATE TABLE ' . $this->wrap_table($blueprint->table)
            . ' (' . implode(', ', $segments) . ')';

        $statements = [$sql];

        foreach ($blueprint->indexes as $index) {
            if ($index['type'] === 'primary') {
                continue;
            }

            $statements[] = $this->compile_index_statement($blueprint, $index);
        }

        foreach ($blueprint->foreignKeys as $foreign) {
            $statements[] = $this->compile_foreign_statement($blueprint, $foreign);
        }

        return $statements;
    }

    /** SQL that changes an existing table. */
    protected function compile_table(blueprint $blueprint): array
    {
        $statements = [];

        foreach ($blueprint->columns as $column) {
            if ($column->change) {
                $statements[] = $this->compile_change($blueprint, $column);
            } else {
                $statements[] = 'ALTER TABLE ' . $this->wrap_table($blueprint->table)
                    . ' ADD COLUMN ' . $this->compile_column_definition($column);
            }
        }

        foreach ($blueprint->indexes as $index) {
            if ($index['type'] === 'primary') {
                $statements[] = 'ALTER TABLE ' . $this->wrap_table($blueprint->table)
                    . ' ADD CONSTRAINT ' . $this->wrap($index['name'] ?? $this->index_name($blueprint, $index['columns'], 'primary'))
                    . ' PRIMARY KEY (' . $this->column_list($index['columns']) . ')';
            } else {
                $statements[] = $this->compile_index_statement($blueprint, $index);
            }
        }

        foreach ($blueprint->foreignKeys as $foreign) {
            $statements[] = $this->compile_foreign_statement($blueprint, $foreign);
        }

        foreach ($blueprint->commands as $command) {
            $statements = array_merge($statements, $this->compile_command($blueprint, $command));
        }

        return $statements;
    }

    /**
     * SQL that changes a column. change() describes the whole column, as in MySQL: without
     * nullable() it becomes NOT NULL, and without default() it has no default.
     */
    private function compile_change(blueprint $blueprint, column_definition $column): string
    {
        // Throws an error for what does not exist here (after(), a calculated column...).
        $this->compile_column_definition($column);

        $table  = 'ALTER TABLE ' . $this->wrap_table($blueprint->table);
        $name   = $this->wrap($column->name);
        $alter  = "ALTER COLUMN {$name}";
        $type   = $this->compile_column_type($column);
        $serial = ['SERIAL' => 'INTEGER', 'BIGSERIAL' => 'BIGINT', 'SMALLSERIAL' => 'SMALLINT'][$type] ?? null;

        // An auto-increment column keeps counting from where it was: only the size changes.
        if ($serial !== null) {
            return "{$table} {$alter} TYPE {$serial}";
        }

        // Converting straight to VARCHAR(5) would cut a longer text without warning; through TEXT it is an error.
        $cast  = preg_match('/^(VAR)?CHAR\(/', $type) === 1 ? 'TEXT' : $type;
        $check = $this->wrap("{$blueprint->table}_{$column->name}_check");
        $steps = [
            // Name that PostgreSQL gives to the CHECK (rule of accepted values) of an enum().
            "DROP CONSTRAINT IF EXISTS {$check}",
            "{$alter} DROP DEFAULT",
            "{$alter} TYPE {$type} USING {$name}::{$cast}",
            $alter . (empty($column->attributes['nullable']) ? ' SET' : ' DROP') . ' NOT NULL',
        ];

        $default = $this->default_expression($column, 'CURRENT_TIMESTAMP');

        if ($default !== null) {
            $steps[] = "{$alter} SET DEFAULT {$default}";
        }

        if ($column->type === 'enum') {
            $steps[] = "ADD CONSTRAINT {$check} " . $this->enum_check($column);
        }

        return "{$table} " . implode(', ', $steps);
    }

    /** SQL that renames the table. */
    protected function compile_rename(blueprint $blueprint): string
    {
        return 'ALTER TABLE ' . $this->wrap_table($blueprint->table)
            . ' RENAME TO ' . $this->wrap_table((string) $blueprint->renameTo);
    }

    /** SQL that drops the table. */
    protected function compile_drop(blueprint $blueprint, bool $ifExists): string
    {
        return 'DROP TABLE ' . ($ifExists ? 'IF EXISTS ' : '') . $this->wrap_table($blueprint->table);
    }

    private function compile_column_definition(column_definition $column): string
    {
        if (
            !empty($column->attributes['after'])
            || !empty($column->attributes['before'])
            || !empty($column->attributes['first'])
        ) {
            $this->unsupported('after/before/first no PostgreSQL (ordem física de coluna não é suportada)');
        }

        $generated = $this->generated_expression($column);

        if ($generated !== null) {
            if (!$generated['stored']) {
                $this->unsupported('virtual_as no PostgreSQL (use stored_as — só STORED)');
            }

            if ($column->change) {
                $this->unsupported('alterar coluna calculada no PostgreSQL (remova e crie de novo)');
            }

            $sql = $this->wrap($column->name) . ' ' . $this->compile_column_type($column)
                . ' GENERATED ALWAYS AS (' . $generated['expression'] . ') STORED';

            $nullable = array_key_exists('nullable', $column->attributes)
                ? (bool) $column->attributes['nullable']
                : false;

            $sql .= $nullable ? ' NULL' : ' NOT NULL';

            if (!empty($column->attributes['primary'])) {
                $sql .= ' PRIMARY KEY';
            }

            return $sql;
        }

        $serial = $this->is_serial_type($column);
        $sql    = $this->wrap($column->name) . ' ' . $this->compile_column_type($column);

        // SERIAL and BIGSERIAL (columns that number themselves) are already NOT NULL.
        if (!$serial) {
            $nullable = array_key_exists('nullable', $column->attributes)
                ? (bool) $column->attributes['nullable']
                : false;

            $sql .= $nullable ? ' NULL' : ' NOT NULL';
        }

        if (!$serial) {
            $default = $this->default_expression($column, 'CURRENT_TIMESTAMP');

            if ($default !== null) {
                $sql .= ' DEFAULT ' . $default;
            }
        }

        if (!empty($column->attributes['useCurrentOnUpdate'])) {
            $this->unsupported('use_current_on_update no PostgreSQL');
        }

        if (!empty($column->attributes['primary'])) {
            $sql .= ' PRIMARY KEY';
        }

        if ($column->type === 'enum') {
            $sql .= ' ' . $this->enum_check($column);
        }

        return $sql;
    }

    private function is_serial_type(column_definition $column): bool
    {
        return in_array($column->type, ['id', 'bigIncrements', 'increments', 'tinyIncrements', 'smallIncrements'], true)
            || (!empty($column->attributes['autoIncrement']) && in_array($column->type, ['integer', 'bigInteger', 'smallInteger', 'tinyInteger'], true));
    }

    /**
     * SQL that creates an index.
     *
     * @param array{type: string, columns: list<string>, name: ?string} $index
     */
    private function compile_index_statement(blueprint $blueprint, array $index): string
    {
        $name = $index['name'] ?? $this->index_name($blueprint, $index['columns'], $index['type']);
        $cols = $this->column_list($index['columns']);

        return match ($index['type']) {
            'unique' => 'CREATE UNIQUE INDEX ' . $this->wrap($name)
                . ' ON ' . $this->wrap_table($blueprint->table) . ' (' . $cols . ')',
            'fullText' => $this->unsupported('fullText no PostgreSQL via Schema Builder (use GIN/tsvector)'),
            'spatialIndex' => $this->unsupported('spatialIndex no PostgreSQL via Schema Builder'),
            default => 'CREATE INDEX ' . $this->wrap($name)
                . ' ON ' . $this->wrap_table($blueprint->table) . ' (' . $cols . ')',
        };
    }

    private function compile_foreign_statement(blueprint $blueprint, foreign_key_definition $foreign): string
    {
        if ($foreign->on === null) {
            throw new builder_exception(
                'Chave estrangeira sem tabela referenciada. Use on() ou constrained().'
            );
        }

        $sql = 'ALTER TABLE ' . $this->wrap_table($blueprint->table)
            . ' ADD CONSTRAINT ' . $this->wrap($this->foreign_name($blueprint, $foreign))
            . ' FOREIGN KEY (' . $this->column_list($foreign->columns) . ')'
            . ' REFERENCES ' . $this->wrap_table($foreign->on)
            . ' (' . $this->column_list($foreign->references) . ')';

        if ($foreign->onDelete !== null) {
            $sql .= ' ON DELETE ' . $foreign->onDelete;
        }

        if ($foreign->onUpdate !== null) {
            $sql .= ' ON UPDATE ' . $foreign->onUpdate;
        }

        return $sql;
    }

    /**
     * SQL of a change that is not a column, index or key to create (drop, rename...).
     *
     * @param array<int, mixed> $command
     * @return list<string>
     */
    private function compile_command(blueprint $blueprint, array $command): array
    {
        $type = $command[0] ?? '';

        return match ($type) {
            'dropColumn' => [
                'ALTER TABLE ' . $this->wrap_table($blueprint->table)
                . ' DROP COLUMN ' . implode(', DROP COLUMN ', array_map(
                    fn (string $column): string => $this->wrap($column),
                    $command[1]
                )),
            ],
            'renameColumn' => [
                'ALTER TABLE ' . $this->wrap_table($blueprint->table)
                . ' RENAME COLUMN ' . $this->wrap($command[1]) . ' TO ' . $this->wrap($command[2]),
            ],
            'dropIndex', 'dropUnique', 'dropFullText', 'dropSpatialIndex' => [
                'DROP INDEX IF EXISTS ' . $this->wrap($this->resolve_index_name($blueprint, $command[1], $type)),
            ],
            'dropPrimary' => [
                is_string($command[1] ?? null)
                    ? 'ALTER TABLE ' . $this->wrap_table($blueprint->table) . ' DROP CONSTRAINT ' . $this->wrap($command[1])
                    : $this->compile_drop_unnamed_primary($blueprint->table),
            ],
            'dropForeign' => [
                'ALTER TABLE ' . $this->wrap_table($blueprint->table)
                . ' DROP CONSTRAINT ' . $this->wrap($this->resolve_index_name($blueprint, $command[1], 'foreign')),
            ],
            default => throw new builder_exception("Comando de alteração desconhecido: {$type}"),
        };
    }

    /**
     * Name of the index to drop: the given name, or the default name built from the columns.
     *
     * @param list<string>|string $index
     */
    private function resolve_index_name(blueprint $blueprint, array|string $index, string $type): string
    {
        if (is_string($index)) {
            return $index;
        }

        $map = [
            'dropIndex' => 'index',
            'dropUnique' => 'unique',
            'dropFullText' => 'fullText',
            'dropSpatialIndex' => 'spatialIndex',
        ];

        if ($type === 'foreign') {
            return $blueprint->table . '_' . implode('_', $index) . '_foreign';
        }

        return $this->index_name($blueprint, $index, $map[$type] ?? 'index');
    }

    /** SQL for drop_primary() without a name: the key's name depends on how it was created, so the database is asked for it. */
    private function compile_drop_unnamed_primary(string $table): string
    {
        $name = $this->quote_string($table);

        return 'DO $mucrm$ DECLARE pk text; BEGIN'
            . " SELECT conname INTO STRICT pk FROM pg_constraint WHERE contype = 'p' AND conrelid = "
            . $this->quote_string($this->wrap_table($table)) . '::regclass;'
            . " EXECUTE format('ALTER TABLE %I DROP CONSTRAINT %I', {$name}, pk);"
            . ' END $mucrm$';
    }

    /** The default value as SQL. */
    protected function format_default(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'TRUE' : 'FALSE';
        }

        return parent::format_default($value);
    }

    protected function type_increments(column_definition $column): string
    {
        return 'SERIAL';
    }

    protected function type_big_increments(column_definition $column): string
    {
        return 'BIGSERIAL';
    }

    protected function type_tiny_increments(column_definition $column): string
    {
        return 'SMALLSERIAL';
    }

    protected function type_small_increments(column_definition $column): string
    {
        return 'SMALLSERIAL';
    }

    protected function type_integer(column_definition $column): string
    {
        if (!empty($column->attributes['autoIncrement'])) {
            return 'SERIAL';
        }

        return 'INTEGER';
    }

    protected function type_tiny_integer(column_definition $column): string
    {
        if (!empty($column->attributes['autoIncrement'])) {
            return 'SMALLSERIAL';
        }

        return 'SMALLINT';
    }

    protected function type_small_integer(column_definition $column): string
    {
        if (!empty($column->attributes['autoIncrement'])) {
            return 'SMALLSERIAL';
        }

        return 'SMALLINT';
    }

    protected function type_medium_integer(column_definition $column): string
    {
        return $this->type_integer($column);
    }

    protected function type_big_integer(column_definition $column): string
    {
        if (!empty($column->attributes['autoIncrement'])) {
            return 'BIGSERIAL';
        }

        return 'BIGINT';
    }

    protected function type_decimal(column_definition $column): string
    {
        $total  = (int) ($column->attributes['total'] ?? 8);
        $places = (int) ($column->attributes['places'] ?? 2);

        return "DECIMAL({$total}, {$places})";
    }

    protected function type_float(column_definition $column): string
    {
        return 'DOUBLE PRECISION';
    }

    protected function type_double(column_definition $column): string
    {
        return 'DOUBLE PRECISION';
    }

    protected function type_boolean(column_definition $column): string
    {
        return 'BOOLEAN';
    }

    protected function type_string(column_definition $column): string
    {
        $length = (int) ($column->attributes['length'] ?? 255);

        return "VARCHAR({$length})";
    }

    protected function type_char(column_definition $column): string
    {
        $length = (int) ($column->attributes['length'] ?? 255);

        return "CHAR({$length})";
    }

    protected function type_text(column_definition $column): string
    {
        return 'TEXT';
    }

    protected function type_medium_text(column_definition $column): string
    {
        return 'TEXT';
    }

    protected function type_long_text(column_definition $column): string
    {
        return 'TEXT';
    }

    protected function type_binary(column_definition $column): string
    {
        return 'BYTEA';
    }

    protected function type_date(column_definition $column): string
    {
        return 'DATE';
    }

    protected function type_date_time(column_definition $column): string
    {
        $precision = (int) ($column->attributes['precision'] ?? 0);

        return $precision > 0 ? "TIMESTAMP({$precision}) WITHOUT TIME ZONE" : 'TIMESTAMP WITHOUT TIME ZONE';
    }

    protected function type_date_time_tz(column_definition $column): string
    {
        $precision = (int) ($column->attributes['precision'] ?? 0);

        return $precision > 0 ? "TIMESTAMP({$precision}) WITH TIME ZONE" : 'TIMESTAMP WITH TIME ZONE';
    }

    protected function type_time(column_definition $column): string
    {
        $precision = (int) ($column->attributes['precision'] ?? 0);

        return $precision > 0 ? "TIME({$precision}) WITHOUT TIME ZONE" : 'TIME WITHOUT TIME ZONE';
    }

    protected function type_time_tz(column_definition $column): string
    {
        $precision = (int) ($column->attributes['precision'] ?? 0);

        return $precision > 0 ? "TIME({$precision}) WITH TIME ZONE" : 'TIME WITH TIME ZONE';
    }

    protected function type_timestamp(column_definition $column): string
    {
        return $this->type_date_time($column);
    }

    protected function type_timestamp_tz(column_definition $column): string
    {
        return $this->type_date_time_tz($column);
    }

    protected function type_year(column_definition $column): string
    {
        return 'SMALLINT';
    }

    protected function type_json(column_definition $column): string
    {
        return 'JSON';
    }

    protected function type_jsonb(column_definition $column): string
    {
        return 'JSONB';
    }

    protected function type_uuid(column_definition $column): string
    {
        return 'UUID';
    }

    /** SQL that makes PostgreSQL create the uuid. */
    protected function auto_uuid_default(column_definition $column): ?string
    {
        return 'gen_random_uuid()';
    }

    protected function type_enum(column_definition $column): string
    {
        // The accepted values become a CHECK, written in compile_column_definition().
        return 'VARCHAR(255)';
    }

    protected function type_set(column_definition $column): string
    {
        $this->unsupported('set no PostgreSQL');
    }
}
