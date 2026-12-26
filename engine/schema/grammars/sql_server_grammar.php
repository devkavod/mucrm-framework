<?php

namespace MUCRM\engine\schema\grammars;

use MUCRM\engine\schema\blueprint;
use MUCRM\engine\schema\builder_exception;
use MUCRM\engine\schema\column_definition;
use MUCRM\engine\schema\foreign_key_definition;

/**
 * Writes the SQL Server SQL that creates and changes tables (sqlsrv and dblib drivers).
 */
final class sql_server_grammar extends grammar
{
    /** Puts the name in brackets: [name]. */
    public function wrap(string $value): string
    {
        return '[' . str_replace(']', ']]', $value) . ']';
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
                array_push($statements, ...$this->compile_change($blueprint, $column));
            } else {
                $statements[] = 'ALTER TABLE ' . $this->wrap_table($blueprint->table)
                    . ' ADD ' . $this->compile_column_definition($column);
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
     * SQL that changes a column. change() describes the whole column, as in MySQL: without nullable()
     * it becomes NOT NULL, and without default() it has no default. Here, DEFAULT and CHECK (rule of
     * accepted values) block the ALTER COLUMN, so they are removed first and created again after it.
     *
     * @return list<string>
     */
    private function compile_change(blueprint $blueprint, column_definition $column): array
    {
        $table      = 'ALTER TABLE ' . $this->wrap_table($blueprint->table);
        $statements = [
            "{$table} ALTER COLUMN " . $this->compile_column_definition($column, true),
        ];

        // A column that numbers itself (identity) has neither of them.
        if (!empty($column->attributes['autoIncrement'])) {
            return $statements;
        }

        array_unshift(
            $statements,
            $this->compile_drop_default_constraint($blueprint->table, $column->name),
            $this->compile_drop_enum_check($blueprint->table, $column->name)
        );

        $default = $this->default_expression($column, 'GETDATE()');

        if ($default !== null) {
            $statements[] = "{$table} ADD DEFAULT {$default} FOR " . $this->wrap($column->name);
        }

        if ($column->type === 'enum') {
            $statements[] = "{$table} ADD " . $this->enum_check($column);
        }

        return $statements;
    }

    /** SQL that renames the table. */
    protected function compile_rename(blueprint $blueprint): string
    {
        return "EXEC sp_rename " . $this->quote_string($blueprint->table)
            . ', ' . $this->quote_string((string) $blueprint->renameTo);
    }

    /** SQL that drops the table. */
    protected function compile_drop(blueprint $blueprint, bool $ifExists): string
    {
        if ($ifExists) {
            return 'IF OBJECT_ID(' . $this->quote_string('dbo.' . $blueprint->table) . ", 'U') IS NOT NULL "
                . 'DROP TABLE ' . $this->wrap_table($blueprint->table);
        }

        return 'DROP TABLE ' . $this->wrap_table($blueprint->table);
    }

    private function compile_column_definition(column_definition $column, bool $alter = false): string
    {
        if (
            !empty($column->attributes['after'])
            || !empty($column->attributes['before'])
            || !empty($column->attributes['first'])
        ) {
            $this->unsupported('after/before/first no SQL Server (ordem física de coluna não é suportada)');
        }

        // Calculated column (stored_as / virtual_as): [column] AS (expression) [PERSISTED],
        // without a type or DEFAULT. NOT NULL and PRIMARY KEY are only accepted with PERSISTED.
        $generated = $this->generated_expression($column);

        if ($generated !== null) {
            if ($column->change) {
                $this->unsupported('alterar coluna calculada no SQL Server (remova e crie de novo)');
            }

            $sql = $this->wrap($column->name) . ' AS (' . $generated['expression'] . ')';

            if (!empty($column->attributes['primary'])) {
                if (!$generated['stored']) {
                    $this->unsupported('primary() em coluna calculada virtual no SQL Server (use stored_as)');
                }

                return $sql . ' PERSISTED NOT NULL' . ($alter ? '' : ' PRIMARY KEY');
            }

            return $sql . ($generated['stored'] ? ' PERSISTED' : '');
        }

        $sql = $this->wrap($column->name) . ' ' . $this->compile_column_type($column);

        if (!empty($column->attributes['autoIncrement']) && !$alter) {
            $sql .= ' IDENTITY(1,1)';
        }

        $nullable = array_key_exists('nullable', $column->attributes)
            ? (bool) $column->attributes['nullable']
            : false;

        $sql .= $nullable ? ' NULL' : ' NOT NULL';

        if (!$alter) {
            // DEFAULT without a name: SQL Server creates one, so the name never repeats between tables.
            $default = $this->default_expression($column, 'GETDATE()');

            if ($default !== null) {
                $sql .= ' DEFAULT ' . $default;
            }

            if (!empty($column->attributes['primary'])) {
                $sql .= ' PRIMARY KEY';
            }

            if ($column->type === 'enum') {
                $sql .= ' ' . $this->enum_check($column);
            }
        }

        if (!empty($column->attributes['useCurrentOnUpdate'])) {
            $this->unsupported('useCurrentOnUpdate no SQL Server');
        }

        // comment() has no effect: on SQL Server a column comment is created by another command
        // (sp_addextendedproperty), not together with the column.

        return $sql;
    }

    /**
     * Filter (WHERE ... IS NOT NULL) for a unique index whose columns accept null. SQL Server's
     * unique index allows only one NULL; with the filter it allows many, as in MySQL and
     * PostgreSQL. It only looks at columns defined in this same blueprint: for an index added later,
     * in schema::table(), there is no way to know if the column accepts null, so there is no filter.
     *
     * @param blueprint    $blueprint Table the index belongs to, with the columns defined on it.
     * @param list<string> $columns   Index columns.
     */
    private function nullable_filter(blueprint $blueprint, array $columns): string
    {
        $conditions = [];

        foreach ($blueprint->columns as $column) {
            if (in_array($column->name, $columns, true) && !empty($column->attributes['nullable'])) {
                $conditions[] = $this->wrap($column->name) . ' IS NOT NULL';
            }
        }

        return $conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions);
    }

    /**
     * SQL that creates an index.
     *
     * @param blueprint                                                   $blueprint Table the index belongs to.
     * @param array{type: string, columns: list<string>, name: ?string} $index     Index definition.
     */
    private function compile_index_statement(blueprint $blueprint, array $index): string
    {
        $name = $index['name'] ?? $this->index_name($blueprint, $index['columns'], $index['type']);
        $cols = $this->column_list($index['columns']);

        return match ($index['type']) {
            'unique' => 'CREATE UNIQUE INDEX ' . $this->wrap($name)
                . ' ON ' . $this->wrap_table($blueprint->table) . ' (' . $cols . ')'
                . $this->nullable_filter($blueprint, $index['columns']),
            'fullText' => $this->unsupported('fullText no SQL Server (use FULLTEXT catalog externo)'),
            'spatialIndex' => $this->unsupported('spatialIndex no SQL Server via Schema Builder'),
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
            $sql .= ' ON DELETE ' . $this->foreign_action($foreign->onDelete);
        }

        if ($foreign->onUpdate !== null) {
            $sql .= ' ON UPDATE ' . $this->foreign_action($foreign->onUpdate);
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
            'dropColumn' => array_merge(...array_map(
                fn (string $column): array => [
                    $this->compile_drop_default_constraint($blueprint->table, $column),
                    $this->compile_drop_column_indexes($blueprint->table, $column),
                    'ALTER TABLE ' . $this->wrap_table($blueprint->table) . ' DROP COLUMN ' . $this->wrap($column),
                ],
                $command[1]
            )),
            'renameColumn' => [
                'EXEC sp_rename '
                . $this->quote_string($blueprint->table . '.' . $command[1])
                . ', ' . $this->quote_string($command[2])
                . ", 'COLUMN'",
            ],
            'dropIndex', 'dropUnique', 'dropFullText', 'dropSpatialIndex' => [
                'DROP INDEX ' . $this->wrap($this->resolve_index_name($blueprint, $command[1], $type))
                . ' ON ' . $this->wrap_table($blueprint->table),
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
     * On SQL Server the DEFAULT of a column is an object with its own name (e.g. DF__tabela__col__4CF5)
     * that blocks DROP COLUMN. This SQL removes it, if it exists, before the column is dropped.
     */
    private function compile_drop_default_constraint(string $table, string $column): string
    {
        $alterTable = str_replace("'", "''", 'ALTER TABLE ' . $this->wrap_table($table) . ' DROP CONSTRAINT ');

        return 'DECLARE @df sysname = (SELECT TOP 1 dc.name FROM sys.default_constraints dc'
            . ' INNER JOIN sys.columns c ON c.object_id = dc.parent_object_id AND c.column_id = dc.parent_column_id'
            . ' WHERE dc.parent_object_id = OBJECT_ID(' . $this->quote_string($table) . ')'
            . ' AND c.name = ' . $this->quote_string($column) . ');'
            // EXEC(...) does not accept functions inside it, so the command is first built in a variable.
            . " DECLARE @drop_df nvarchar(400) = N'" . $alterTable . "' + QUOTENAME(@df);"
            . ' IF @df IS NOT NULL EXEC(@drop_df);';
    }

    /**
     * SQL that drops the indexes and unique constraints of a column before the column itself, which
     * MySQL does by itself. The primary key is never dropped. It uses a simple loop, which works
     * on SQL Server 2008 and newer (STRING_AGG does not).
     */
    private function compile_drop_column_indexes(string $table, string $column): string
    {
        $wrapped = str_replace("'", "''", $this->wrap_table($table));

        return 'DECLARE @ix sysname, @ix_uc bit, @drop_ix nvarchar(800);'
            . ' WHILE 1 = 1 BEGIN'
            . ' SELECT TOP 1 @ix = i.name, @ix_uc = i.is_unique_constraint FROM sys.indexes i'
            . ' INNER JOIN sys.index_columns ic ON ic.object_id = i.object_id AND ic.index_id = i.index_id'
            . ' INNER JOIN sys.columns c ON c.object_id = ic.object_id AND c.column_id = ic.column_id'
            . ' WHERE i.object_id = OBJECT_ID(' . $this->quote_string($table) . ')'
            . ' AND c.name = ' . $this->quote_string($column)
            . ' AND i.is_primary_key = 0 AND i.name IS NOT NULL;'
            . ' IF @@ROWCOUNT = 0 BREAK;'
            . " SET @drop_ix = CASE WHEN @ix_uc = 1"
            . " THEN N'ALTER TABLE " . $wrapped . " DROP CONSTRAINT ' + QUOTENAME(@ix)"
            . " ELSE N'DROP INDEX ' + QUOTENAME(@ix) + N' ON " . $wrapped . "' END;"
            . ' EXEC(@drop_ix);'
            . ' END';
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

        $nameType = $map[$type] ?? 'index';

        if ($type === 'foreign') {
            return $blueprint->table . '_' . implode('_', $index) . '_foreign';
        }

        return $this->index_name($blueprint, $index, $nameType);
    }

    /** SQL Server does not have RESTRICT. NO ACTION does the same: refuses to delete the row. */
    private function foreign_action(string $action): string
    {
        return $action === 'RESTRICT' ? 'NO ACTION' : $action;
    }

    /** SQL for drop_primary() without a name: SQL Server chose the key's name, so it is asked for it. */
    private function compile_drop_unnamed_primary(string $table): string
    {
        $alter = str_replace("'", "''", 'ALTER TABLE ' . $this->wrap_table($table) . ' DROP CONSTRAINT ');

        return "DECLARE @pk sysname = (SELECT name FROM sys.key_constraints WHERE type = 'PK'"
            . ' AND parent_object_id = OBJECT_ID(' . $this->quote_string($table) . '));'
            . " IF @pk IS NULL RAISERROR('A tabela não tem chave primária.', 16, 1)"
            . " ELSE BEGIN DECLARE @drop_pk nvarchar(400) = N'" . $alter . "' + QUOTENAME(@pk); EXEC(@drop_pk); END;";
    }

    /** SQL that drops the CHECK (rule of accepted values) of an enum(), which has no known name. */
    private function compile_drop_enum_check(string $table, string $column): string
    {
        $alter = str_replace("'", "''", 'ALTER TABLE ' . $this->wrap_table($table) . ' DROP CONSTRAINT ');
        $start = '(' . $this->wrap($column) . '=';

        return 'DECLARE @ck sysname = (SELECT TOP 1 ck.name FROM sys.check_constraints ck'
            . ' INNER JOIN sys.columns c ON c.object_id = ck.parent_object_id AND c.column_id = ck.parent_column_id'
            . ' WHERE ck.parent_object_id = OBJECT_ID(' . $this->quote_string($table) . ')'
            . ' AND c.name = ' . $this->quote_string($column)
            . ' AND ck.is_system_named = 1 AND LEFT(ck.definition, ' . strlen($start) . ') = ' . $this->quote_string($start) . ');'
            . " DECLARE @drop_ck nvarchar(400) = N'" . $alter . "' + QUOTENAME(@ck);"
            . ' IF @ck IS NOT NULL EXEC(@drop_ck);';
    }

    protected function type_integer(column_definition $column): string
    {
        return 'INT';
    }

    protected function type_tiny_integer(column_definition $column): string
    {
        return 'TINYINT';
    }

    protected function type_small_integer(column_definition $column): string
    {
        return 'SMALLINT';
    }

    protected function type_medium_integer(column_definition $column): string
    {
        return 'INT';
    }

    protected function type_big_integer(column_definition $column): string
    {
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
        return 'FLOAT';
    }

    protected function type_double(column_definition $column): string
    {
        return 'FLOAT';
    }

    protected function type_boolean(column_definition $column): string
    {
        return 'BIT';
    }

    protected function type_string(column_definition $column): string
    {
        $length = (int) ($column->attributes['length'] ?? 255);

        return "NVARCHAR({$length})";
    }

    protected function type_char(column_definition $column): string
    {
        $length = (int) ($column->attributes['length'] ?? 255);

        return "NCHAR({$length})";
    }

    protected function type_text(column_definition $column): string
    {
        return 'NVARCHAR(MAX)';
    }

    protected function type_medium_text(column_definition $column): string
    {
        return 'NVARCHAR(MAX)';
    }

    protected function type_long_text(column_definition $column): string
    {
        return 'NVARCHAR(MAX)';
    }

    protected function type_binary(column_definition $column): string
    {
        return 'VARBINARY(MAX)';
    }

    protected function type_date(column_definition $column): string
    {
        return 'DATE';
    }

    protected function type_date_time(column_definition $column): string
    {
        return 'DATETIME2';
    }

    protected function type_date_time_tz(column_definition $column): string
    {
        return 'DATETIMEOFFSET';
    }

    protected function type_time(column_definition $column): string
    {
        return 'TIME';
    }

    protected function type_time_tz(column_definition $column): string
    {
        return 'TIME';
    }

    protected function type_timestamp(column_definition $column): string
    {
        return 'DATETIME2';
    }

    protected function type_timestamp_tz(column_definition $column): string
    {
        return 'DATETIMEOFFSET';
    }

    protected function type_year(column_definition $column): string
    {
        return 'SMALLINT';
    }

    protected function type_json(column_definition $column): string
    {
        return 'NVARCHAR(MAX)';
    }

    protected function type_jsonb(column_definition $column): string
    {
        $this->unsupported('jsonb no SQL Server');
    }

    protected function type_uuid(column_definition $column): string
    {
        return 'UNIQUEIDENTIFIER';
    }

    protected function type_ulid(column_definition $column): string
    {
        return 'NCHAR(26)';
    }

    /** SQL that makes SQL Server create the uuid. */
    protected function auto_uuid_default(column_definition $column): ?string
    {
        return 'NEWID()';
    }

    protected function type_enum(column_definition $column): string
    {
        // The accepted values become a CHECK, written in compile_column_definition().
        $allowed = $column->attributes['allowed'] ?? [];
        $length  = max(1, ...array_map(static fn ($value): int => strlen((string) $value), $allowed ?: ['']));

        return "NVARCHAR({$length})";
    }

    protected function type_set(column_definition $column): string
    {
        $this->unsupported('set no SQL Server');
    }
}
