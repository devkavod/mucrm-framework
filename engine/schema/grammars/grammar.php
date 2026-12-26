<?php

namespace MUCRM\engine\schema\grammars;

use MUCRM\engine\schema\blueprint;
use MUCRM\engine\schema\builder_exception;
use MUCRM\engine\schema\column_definition;
use MUCRM\engine\schema\foreign_key_definition;

/**
 * Base of the schema grammars. A grammar turns a blueprint into the SQL of one database.
 */
abstract class grammar
{
    /** Puts the database's quotes around a table or column name. */
    abstract public function wrap(string $value): string;

    /**
     * Turns the blueprint into SQL.
     *
     * @return list<string>
     */
    public function compile(blueprint $blueprint): array
    {
        return match ($blueprint->action) {
            'create' => $this->compile_create($blueprint),
            'table'  => $this->compile_table($blueprint),
            'rename' => [$this->compile_rename($blueprint)],
            'drop'   => [$this->compile_drop($blueprint, false)],
            'dropIfExists' => [$this->compile_drop($blueprint, true)],
            default  => throw new builder_exception("Ação de blueprint desconhecida: {$blueprint->action}"),
        };
    }

    /**
     * SQL that creates the table.
     *
     * @return list<string>
     */
    abstract protected function compile_create(blueprint $blueprint): array;

    /**
     * SQL that changes an existing table.
     *
     * @return list<string>
     */
    abstract protected function compile_table(blueprint $blueprint): array;

    /** SQL that renames the table. */
    abstract protected function compile_rename(blueprint $blueprint): string;

    /** SQL that drops the table. */
    abstract protected function compile_drop(blueprint $blueprint, bool $ifExists): string;

    // Each type_*() method returns the SQL type of one kind of column in this database
    // (type_string() returns VARCHAR(255) on MySQL, for example).

    abstract protected function type_string(column_definition $column): string;

    /** SQL type of the column. */
    public function compile_column_type(column_definition $column): string
    {
        return match ($column->type) {
            'id', 'bigIncrements' => $this->type_big_increments($column),
            'increments' => $this->type_increments($column),
            'tinyIncrements' => $this->type_tiny_increments($column),
            'smallIncrements' => $this->type_small_increments($column),
            'integer' => $this->type_integer($column),
            'tinyInteger' => $this->type_tiny_integer($column),
            'smallInteger' => $this->type_small_integer($column),
            'mediumInteger' => $this->type_medium_integer($column),
            'bigInteger', 'foreignId' => $this->type_big_integer($column),
            'decimal' => $this->type_decimal($column),
            'float' => $this->type_float($column),
            'double' => $this->type_double($column),
            'boolean' => $this->type_boolean($column),
            'string' => $this->type_string($column),
            'char' => $this->type_char($column),
            'text' => $this->type_text($column),
            'mediumText' => $this->type_medium_text($column),
            'longText' => $this->type_long_text($column),
            'binary' => $this->type_binary($column),
            'date' => $this->type_date($column),
            'dateTime' => $this->type_date_time($column),
            'dateTimeTz' => $this->type_date_time_tz($column),
            'time' => $this->type_time($column),
            'timeTz' => $this->type_time_tz($column),
            'timestamp' => $this->type_timestamp($column),
            'timestampTz' => $this->type_timestamp_tz($column),
            'year' => $this->type_year($column),
            'json' => $this->type_json($column),
            'jsonb' => $this->type_jsonb($column),
            'uuid', 'foreignUuid' => $this->type_uuid($column),
            'ulid' => $this->type_ulid($column),
            'enum' => $this->type_enum($column),
            'set' => $this->type_set($column),
            default => throw new builder_exception("Tipo de coluna não suportado: {$column->type}"),
        };
    }

    protected function type_increments(column_definition $column): string
    {
        return $this->type_integer($column);
    }

    protected function type_big_increments(column_definition $column): string
    {
        return $this->type_big_integer($column);
    }

    protected function type_tiny_increments(column_definition $column): string
    {
        return $this->type_tiny_integer($column);
    }

    protected function type_small_increments(column_definition $column): string
    {
        return $this->type_small_integer($column);
    }

    abstract protected function type_integer(column_definition $column): string;

    abstract protected function type_tiny_integer(column_definition $column): string;

    abstract protected function type_small_integer(column_definition $column): string;

    abstract protected function type_medium_integer(column_definition $column): string;

    abstract protected function type_big_integer(column_definition $column): string;

    abstract protected function type_decimal(column_definition $column): string;

    abstract protected function type_float(column_definition $column): string;

    abstract protected function type_double(column_definition $column): string;

    abstract protected function type_boolean(column_definition $column): string;

    abstract protected function type_char(column_definition $column): string;

    abstract protected function type_text(column_definition $column): string;

    abstract protected function type_medium_text(column_definition $column): string;

    abstract protected function type_long_text(column_definition $column): string;

    abstract protected function type_binary(column_definition $column): string;

    abstract protected function type_date(column_definition $column): string;

    abstract protected function type_date_time(column_definition $column): string;

    abstract protected function type_date_time_tz(column_definition $column): string;

    abstract protected function type_time(column_definition $column): string;

    abstract protected function type_time_tz(column_definition $column): string;

    abstract protected function type_timestamp(column_definition $column): string;

    abstract protected function type_timestamp_tz(column_definition $column): string;

    abstract protected function type_year(column_definition $column): string;

    abstract protected function type_json(column_definition $column): string;

    abstract protected function type_jsonb(column_definition $column): string;

    abstract protected function type_uuid(column_definition $column): string;

    /** A ULID always has 26 characters. */
    protected function type_ulid(column_definition $column): string
    {
        return 'CHAR(26)';
    }

    abstract protected function type_enum(column_definition $column): string;

    abstract protected function type_set(column_definition $column): string;

    /** The column's DEFAULT value as SQL, or null when it has none. $now is the SQL of the current date. */
    protected function default_expression(column_definition $column, string $now): ?string
    {
        if (!empty($column->attributes['useCurrent'])) {
            return $now;
        }

        if (!empty($column->attributes['defaultRaw'])) {
            return (string) $column->attributes['defaultRaw'];
        }

        if (array_key_exists('default', $column->attributes)) {
            return $this->format_default($column->attributes['default']);
        }

        return $this->should_auto_uuid_default($column) ? $this->auto_uuid_default($column) : null;
    }

    /** Rule that accepts only the values of the enum() (CHECK), for the databases without an ENUM type. */
    protected function enum_check(column_definition $column): string
    {
        $list = implode(', ', array_map(fn ($value) => $this->quote_string((string) $value), $column->attributes['allowed'] ?? []));

        return 'CHECK (' . $this->wrap($column->name) . ' IN (' . $list . '))';
    }

    /** The table name in quotes. */
    protected function wrap_table(string $table): string
    {
        return $this->wrap($table);
    }

    /**
     * The column names in quotes, separated by commas.
     *
     * @param list<string> $columns
     */
    protected function column_list(array $columns): string
    {
        return implode(', ', array_map(fn (string $column): string => $this->wrap($column), $columns));
    }

    /** A text as SQL, with its quotes made safe. */
    protected function quote_string(string $value): string
    {
        return "'" . str_replace("'", "''", $value) . "'";
    }

    /** The default value as SQL. */
    protected function format_default(mixed $value): string
    {
        if ($value === null) {
            return 'NULL';
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return $this->quote_string((string) $value);
    }

    /**
     * SQL that makes the database create a uuid for the primary key: NEWID(), (UUID())...
     * Because of this, migrations do not need defaultRaw.
     */
    protected function auto_uuid_default(column_definition $column): ?string
    {
        return null;
    }

    /** Does this column need a uuid created by the database? */
    protected function should_auto_uuid_default(column_definition $column): bool
    {
        if ($column->type !== 'uuid') {
            return false;
        }

        if (empty($column->attributes['primary'])) {
            return false;
        }

        if (!empty($column->attributes['defaultRaw'])) {
            return false;
        }

        if (array_key_exists('default', $column->attributes)) {
            return false;
        }

        if (!empty($column->attributes['useCurrent'])) {
            return false;
        }

        return true;
    }

    /**
     * SQL expression of a calculated column, set by stored_as() or virtual_as().
     *
     * @return array{expression: string, stored: bool}|null null when it is not a calculated column.
     *
     * @throws builder_exception If the calculated column also has default, useCurrent,
     *                           useCurrentOnUpdate, or autoIncrement.
     */
    protected function generated_expression(column_definition $column): ?array
    {
        foreach (['storedAs' => true, 'virtualAs' => false] as $attribute => $stored) {
            $expression = trim((string) ($column->attributes[$attribute] ?? ''));

            if ($expression === '') {
                continue;
            }

            $conflicts = array_filter(
                ['default', 'defaultRaw', 'useCurrent', 'useCurrentOnUpdate', 'autoIncrement'],
                static fn (string $key): bool => $key === 'default'
                    ? array_key_exists('default', $column->attributes)
                    : !empty($column->attributes[$key])
            );

            if ($conflicts !== []) {
                throw new builder_exception(
                    "Coluna calculada [{$column->name}] não aceita " . implode(', ', $conflicts)
                    . ': o valor vem da expressão.'
                );
            }

            return ['expression' => $expression, 'stored' => $stored];
        }

        return null;
    }

    /** Default name of an index: {table}_{columns}_{type}. */
    protected function index_name(blueprint $blueprint, array $columns, string $type): string
    {
        $suffix = match ($type) {
            'primary' => 'primary',
            'unique' => 'unique',
            'fullText' => 'fulltext',
            'spatialIndex' => 'spatial',
            default => 'index',
        };

        return $blueprint->table . '_' . implode('_', $columns) . '_' . $suffix;
    }

    /** Name of the foreign key: the given one or the default, {table}_{columns}_foreign. */
    protected function foreign_name(blueprint $blueprint, foreign_key_definition $foreign): string
    {
        if ($foreign->name !== null) {
            return $foreign->name;
        }

        return $blueprint->table . '_' . implode('_', $foreign->columns) . '_foreign';
    }

    /**
     * Stops with an error saying that the database does not have this feature.
     *
     * @throws builder_exception
     */
    protected function unsupported(string $feature): never
    {
        throw new builder_exception(
            "O recurso [{$feature}] não é suportado pelo driver de schema atual."
        );
    }
}
