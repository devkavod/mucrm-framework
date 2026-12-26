<?php

namespace MUCRM\engine\schema\grammars;

use MUCRM\engine\schema\blueprint;
use MUCRM\engine\schema\column_definition;
use MUCRM\engine\schema\foreign_key_definition;

/**
 * Writes the MySQL SQL that creates and changes tables.
 */
final class mysql_grammar extends grammar
{
    /** Puts the name in backticks: `name`. */
    public function wrap(string $value): string
    {
        return '`' . str_replace('`', '``', $value) . '`';
    }

    /** A text as SQL. On MySQL the backslash must be made safe too, not only the quotes. */
    protected function quote_string(string $value): string
    {
        return parent::quote_string(str_replace('\\', '\\\\', $value));
    }

    /** SQL that creates the table, with its indexes and foreign keys. */
    protected function compile_create(blueprint $blueprint): array
    {
        $segments = [];

        foreach ($blueprint->columns as $column) {
            $segments[] = $this->compile_column_definition($column, false);
        }

        foreach ($blueprint->indexes as $index) {
            $segments[] = $this->compile_index_inline($blueprint, $index);
        }

        foreach ($blueprint->foreignKeys as $foreign) {
            $segments[] = $this->compile_foreign_inline($blueprint, $foreign);
        }

        $sql = 'CREATE TABLE ' . $this->wrap_table($blueprint->table)
            . ' (' . implode(', ', $segments) . ') '
            . 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

        return [$sql];
    }

    /** SQL that changes an existing table. */
    protected function compile_table(blueprint $blueprint): array
    {
        $statements = [];

        foreach ($blueprint->columns as $column) {
            if ($column->change) {
                $statements[] = 'ALTER TABLE ' . $this->wrap_table($blueprint->table)
                    . ' MODIFY COLUMN ' . $this->compile_column_definition($column, true);
            } else {
                $statements[] = 'ALTER TABLE ' . $this->wrap_table($blueprint->table)
                    . ' ADD COLUMN ' . $this->compile_column_definition($column, true);
            }
        }

        foreach ($blueprint->indexes as $index) {
            $statements[] = 'ALTER TABLE ' . $this->wrap_table($blueprint->table)
                . ' ADD ' . $this->compile_index_inline($blueprint, $index);
        }

        foreach ($blueprint->foreignKeys as $foreign) {
            $statements[] = 'ALTER TABLE ' . $this->wrap_table($blueprint->table)
                . ' ADD ' . $this->compile_foreign_inline($blueprint, $foreign);
        }

        foreach ($blueprint->commands as $command) {
            $statements = array_merge($statements, $this->compile_command($blueprint, $command));
        }

        return $statements;
    }

    /** SQL that renames the table. */
    protected function compile_rename(blueprint $blueprint): string
    {
        return 'RENAME TABLE ' . $this->wrap_table($blueprint->table)
            . ' TO ' . $this->wrap_table((string) $blueprint->renameTo);
    }

    /** SQL that drops the table. */
    protected function compile_drop(blueprint $blueprint, bool $ifExists): string
    {
        return 'DROP TABLE ' . ($ifExists ? 'IF EXISTS ' : '') . $this->wrap_table($blueprint->table);
    }

    private function compile_column_definition(column_definition $column, bool $alter = false): string
    {
        $sql = $this->wrap($column->name) . ' ' . $this->compile_column_type($column);

        if (!empty($column->attributes['unsigned']) && !str_contains(strtoupper($sql), 'UNSIGNED')) {
            $sql .= ' UNSIGNED';
        }

        // Calculated column (stored_as / virtual_as): it cannot have DEFAULT or AUTO_INCREMENT.
        $generated = $this->generated_expression($column);

        if ($generated !== null) {
            $sql .= ' GENERATED ALWAYS AS (' . $generated['expression'] . ') ' . ($generated['stored'] ? 'STORED' : 'VIRTUAL');
        }

        if ($generated === null && !empty($column->attributes['autoIncrement'])) {
            $sql .= ' AUTO_INCREMENT';
        }

        $nullable = array_key_exists('nullable', $column->attributes)
            ? (bool) $column->attributes['nullable']
            : false;

        // A calculated column goes without NULL or NOT NULL, because MariaDB refuses both.
        if ($generated === null) {
            $sql .= $nullable ? ' NULL' : ' NOT NULL';
        }

        // A calculated column has no DEFAULT: the value comes from the expression.
        if ($generated === null) {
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
            $sql .= ' ON UPDATE CURRENT_TIMESTAMP';
        }

        if (!empty($column->attributes['comment'])) {
            $sql .= ' COMMENT ' . $this->quote_string((string) $column->attributes['comment']);
        }

        // MySQL only accepts AFTER and FIRST in ALTER TABLE.
        if ($alter) {
            if (!empty($column->attributes['first'])) {
                $sql .= ' FIRST';
            } elseif (!empty($column->attributes['after'])) {
                $sql .= ' AFTER ' . $this->wrap((string) $column->attributes['after']);
            }
        }

        if (!empty($column->attributes['primary'])) {
            $sql .= ' PRIMARY KEY';
        }

        return $sql;
    }

    /**
     * SQL of an index, to go inside CREATE TABLE or ALTER TABLE.
     *
     * @param blueprint                                                   $blueprint Table the index belongs to.
     * @param array{type: string, columns: list<string>, name: ?string} $index     Index definition.
     */
    private function compile_index_inline(blueprint $blueprint, array $index): string
    {
        $name = $index['name'] ?? $this->index_name($blueprint, $index['columns'], $index['type']);
        $cols = $this->column_list($index['columns']);

        return match ($index['type']) {
            'primary' => 'PRIMARY KEY (' . $cols . ')',
            'unique' => 'UNIQUE KEY ' . $this->wrap($name) . ' (' . $cols . ')',
            'fullText' => 'FULLTEXT KEY ' . $this->wrap($name) . ' (' . $cols . ')',
            'spatialIndex' => 'SPATIAL KEY ' . $this->wrap($name) . ' (' . $cols . ')',
            default => 'KEY ' . $this->wrap($name) . ' (' . $cols . ')',
        };
    }

    private function compile_foreign_inline(blueprint $blueprint, foreign_key_definition $foreign): string
    {
        if ($foreign->on === null) {
            throw new \MUCRM\engine\schema\builder_exception(
                'Chave estrangeira sem tabela referenciada. Use on() ou constrained().'
            );
        }

        $sql = 'CONSTRAINT ' . $this->wrap($this->foreign_name($blueprint, $foreign))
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
     * @param blueprint         $blueprint Table being altered.
     * @param array<int, mixed> $command   Command: [type, arguments...].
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
                'ALTER TABLE ' . $this->wrap_table($blueprint->table)
                . ' DROP INDEX ' . $this->wrap($this->resolve_index_name($blueprint, $command[1], $type)),
            ],
            'dropPrimary' => [
                'ALTER TABLE ' . $this->wrap_table($blueprint->table) . ' DROP PRIMARY KEY',
            ],
            'dropForeign' => [
                'ALTER TABLE ' . $this->wrap_table($blueprint->table)
                . ' DROP FOREIGN KEY ' . $this->wrap($this->resolve_index_name($blueprint, $command[1], 'foreign')),
            ],
            default => throw new \MUCRM\engine\schema\builder_exception("Comando de alteração desconhecido: {$type}"),
        };
    }

    /**
     * Name of the index to drop: the given name, or the default name built from the columns.
     *
     * @param blueprint           $blueprint Table the index belongs to.
     * @param list<string>|string $index     Index name or list of columns.
     * @param string              $type      Command (dropIndex, dropUnique, dropFullText, dropSpatialIndex, or foreign).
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

    protected function type_integer(column_definition $column): string
    {
        return 'INT' . (!empty($column->attributes['unsigned']) ? ' UNSIGNED' : '');
    }

    protected function type_tiny_integer(column_definition $column): string
    {
        return 'TINYINT' . (!empty($column->attributes['unsigned']) ? ' UNSIGNED' : '');
    }

    protected function type_small_integer(column_definition $column): string
    {
        return 'SMALLINT' . (!empty($column->attributes['unsigned']) ? ' UNSIGNED' : '');
    }

    protected function type_medium_integer(column_definition $column): string
    {
        return 'MEDIUMINT' . (!empty($column->attributes['unsigned']) ? ' UNSIGNED' : '');
    }

    protected function type_big_integer(column_definition $column): string
    {
        return 'BIGINT' . (!empty($column->attributes['unsigned']) ? ' UNSIGNED' : '');
    }

    protected function type_decimal(column_definition $column): string
    {
        $total  = (int) ($column->attributes['total'] ?? 8);
        $places = (int) ($column->attributes['places'] ?? 2);

        return "DECIMAL({$total}, {$places})";
    }

    protected function type_float(column_definition $column): string
    {
        return 'DOUBLE';
    }

    protected function type_double(column_definition $column): string
    {
        $total  = $column->attributes['total'] ?? null;
        $places = $column->attributes['places'] ?? null;

        if ($total !== null && $places !== null) {
            return "DOUBLE({$total}, {$places})";
        }

        return 'DOUBLE';
    }

    protected function type_boolean(column_definition $column): string
    {
        return 'TINYINT(1)';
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
        return 'MEDIUMTEXT';
    }

    protected function type_long_text(column_definition $column): string
    {
        return 'LONGTEXT';
    }

    protected function type_binary(column_definition $column): string
    {
        return 'BLOB';
    }

    protected function type_date(column_definition $column): string
    {
        return 'DATE';
    }

    protected function type_date_time(column_definition $column): string
    {
        $precision = (int) ($column->attributes['precision'] ?? 0);

        return $precision > 0 ? "DATETIME({$precision})" : 'DATETIME';
    }

    protected function type_date_time_tz(column_definition $column): string
    {
        return $this->type_date_time($column);
    }

    protected function type_time(column_definition $column): string
    {
        $precision = (int) ($column->attributes['precision'] ?? 0);

        return $precision > 0 ? "TIME({$precision})" : 'TIME';
    }

    protected function type_time_tz(column_definition $column): string
    {
        return $this->type_time($column);
    }

    protected function type_timestamp(column_definition $column): string
    {
        $precision = (int) ($column->attributes['precision'] ?? 0);

        return $precision > 0 ? "TIMESTAMP({$precision})" : 'TIMESTAMP';
    }

    protected function type_timestamp_tz(column_definition $column): string
    {
        return $this->type_timestamp($column);
    }

    protected function type_year(column_definition $column): string
    {
        return 'YEAR';
    }

    protected function type_json(column_definition $column): string
    {
        return 'JSON';
    }

    protected function type_jsonb(column_definition $column): string
    {
        $this->unsupported('jsonb no MySQL');
    }

    protected function type_uuid(column_definition $column): string
    {
        return 'CHAR(36)';
    }

    /** Must be the same type as uuid(), CHAR(36): a foreign key needs equal types on both sides. */
    protected function type_ulid(column_definition $column): string
    {
        return 'CHAR(36)';
    }

    /** SQL that makes MySQL create the uuid. */
    protected function auto_uuid_default(column_definition $column): ?string
    {
        return '(UUID())';
    }

    protected function type_enum(column_definition $column): string
    {
        $allowed = $column->attributes['allowed'] ?? [];
        $list    = implode(', ', array_map(fn ($value) => $this->quote_string((string) $value), $allowed));

        return "ENUM({$list})";
    }

    protected function type_set(column_definition $column): string
    {
        $allowed = $column->attributes['allowed'] ?? [];
        $list    = implode(', ', array_map(fn ($value) => $this->quote_string((string) $value), $allowed));

        return "SET({$list})";
    }
}
