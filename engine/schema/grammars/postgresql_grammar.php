<?php

namespace MUCRM\engine\schema\grammars;

use MUCRM\engine\schema\blueprint;
use MUCRM\engine\schema\builder_exception;
use MUCRM\engine\schema\column_definition;
use MUCRM\engine\schema\foreign_key_definition;

/**
 * PostgreSQL DDL grammar.
 *
 * UNSIGNED is ignored (it does not exist on PostgreSQL). virtual_as, set, after/first/before,
 * and use_current_on_update raise an explicit error. stored_as → GENERATED ALWAYS AS (...) STORED.
 */
final class postgresql_grammar extends grammar
{
    public function wrap(string $value): string
    {
        return '"' . str_replace('"', '""', $value) . '"';
    }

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

    protected function compile_table(blueprint $blueprint): array
    {
        $statements = [];

        foreach ($blueprint->columns as $column) {
            if ($column->change) {
                // A generated column cannot be altered in place — compile_column_definition refuses.
                if ($this->generated_expression($column) !== null) {
                    $this->compile_column_definition($column);
                }

                $statements[] = 'ALTER TABLE ' . $this->wrap_table($blueprint->table)
                    . ' ALTER COLUMN ' . $this->wrap($column->name)
                    . ' TYPE ' . $this->compile_column_type($column);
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

    protected function compile_rename(blueprint $blueprint): string
    {
        return 'ALTER TABLE ' . $this->wrap_table($blueprint->table)
            . ' RENAME TO ' . $this->wrap_table((string) $blueprint->renameTo);
    }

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

        // SERIAL / BIGSERIAL already imply NOT NULL and a sequence.
        if (!$serial) {
            $nullable = array_key_exists('nullable', $column->attributes)
                ? (bool) $column->attributes['nullable']
                : false;

            $sql .= $nullable ? ' NULL' : ' NOT NULL';
        }

        if (!$serial) {
            if (!empty($column->attributes['useCurrent'])) {
                $sql .= ' DEFAULT CURRENT_TIMESTAMP';
            } elseif (!empty($column->attributes['defaultRaw'])) {
                $sql .= ' DEFAULT ' . (string) $column->attributes['defaultRaw'];
            } elseif (array_key_exists('default', $column->attributes)) {
                $sql .= ' DEFAULT ' . $this->format_default($column->attributes['default']);
            } elseif ($this->should_auto_uuid_default($column)) {
                $sql .= ' DEFAULT ' . (string) $this->auto_uuid_default($column);
            }
        }

        if (!empty($column->attributes['useCurrentOnUpdate'])) {
            $this->unsupported('use_current_on_update no PostgreSQL');
        }

        if (!empty($column->attributes['primary'])) {
            $sql .= ' PRIMARY KEY';
        }

        if ($column->type === 'enum') {
            $allowed = $column->attributes['allowed'] ?? [];
            $list    = implode(', ', array_map(fn ($value) => $this->quote_string((string) $value), $allowed));
            $sql .= ' CHECK (' . $this->wrap($column->name) . ' IN (' . $list . '))';
        }

        return $sql;
    }

    private function is_serial_type(column_definition $column): bool
    {
        return in_array($column->type, ['id', 'bigIncrements', 'increments', 'tinyIncrements', 'smallIncrements'], true)
            || (!empty($column->attributes['autoIncrement']) && in_array($column->type, ['integer', 'bigInteger', 'smallInteger', 'tinyInteger'], true));
    }

    /**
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
                'ALTER TABLE ' . $this->wrap_table($blueprint->table)
                . ' DROP CONSTRAINT ' . $this->wrap(
                    is_string($command[1] ?? null)
                        ? $command[1]
                        : $this->index_name($blueprint, ['id'], 'primary')
                ),
            ],
            'dropForeign' => [
                'ALTER TABLE ' . $this->wrap_table($blueprint->table)
                . ' DROP CONSTRAINT ' . $this->wrap($this->resolve_index_name($blueprint, $command[1], 'foreign')),
            ],
            default => throw new builder_exception("Comando de alteração desconhecido: {$type}"),
        };
    }

    /**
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
            'foreign' => 'index',
        ];

        if ($type === 'foreign') {
            return $blueprint->table . '_' . implode('_', $index) . '_foreign';
        }

        return $this->index_name($blueprint, $index, $map[$type] ?? 'index');
    }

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

    protected function auto_uuid_default(column_definition $column): ?string
    {
        return 'gen_random_uuid()';
    }

    protected function type_enum(column_definition $column): string
    {
        // CHECK is emitted in compile_column_definition.
        return 'VARCHAR(255)';
    }

    protected function type_set(column_definition $column): string
    {
        $this->unsupported('set no PostgreSQL');
    }
}
