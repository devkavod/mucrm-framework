<?php

namespace MUCRM\engine\schema\grammars;

use MUCRM\engine\schema\blueprint;
use MUCRM\engine\schema\builder_exception;
use MUCRM\engine\schema\column_definition;
use MUCRM\engine\schema\foreign_key_definition;

/**
 * SQL Server DDL grammar (sqlsrv and dblib drivers).
 */
final class sql_server_grammar extends grammar
{
    /** Wraps the identifier in brackets: [name]. */
    public function wrap(string $value): string
    {
        return '[' . str_replace(']', ']]', $value) . ']';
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
                $statements[] = 'ALTER TABLE ' . $this->wrap_table($blueprint->table)
                    . ' ALTER COLUMN ' . $this->compile_column_definition($column, true);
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

    protected function compile_rename(blueprint $blueprint): string
    {
        return "EXEC sp_rename " . $this->quote_string($blueprint->table)
            . ', ' . $this->quote_string((string) $blueprint->renameTo);
    }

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

        // Generated column (stored_as / virtual_as): [column] AS (expression) [PERSISTED],
        // with no type and no DEFAULT. NOT NULL and PRIMARY KEY require PERSISTED.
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
            // DEFAULT with no explicit name: avoids CONSTRAINT name collisions across tables.
            if (!empty($column->attributes['useCurrent'])) {
                $sql .= ' DEFAULT GETDATE()';
            } elseif (!empty($column->attributes['defaultRaw'])) {
                $sql .= ' DEFAULT ' . (string) $column->attributes['defaultRaw'];
            } elseif (array_key_exists('default', $column->attributes)) {
                $sql .= ' DEFAULT ' . $this->format_default($column->attributes['default']);
            } elseif ($this->should_auto_uuid_default($column)) {
                $sql .= ' DEFAULT ' . (string) $this->auto_uuid_default($column);
            }

            if (!empty($column->attributes['primary'])) {
                $sql .= ' PRIMARY KEY';
            }
        }

        if (!empty($column->attributes['useCurrentOnUpdate'])) {
            $this->unsupported('useCurrentOnUpdate no SQL Server');
        }

        // comment() is ignored: on SQL Server column comments are extended
        // properties (sp_addextendedproperty), outside the column DDL.

        return $sql;
    }

    /**
     * WHERE ... IS NOT NULL filter for a unique index on nullable columns defined on
     * this blueprint. On SQL Server a unique index allows a single NULL; the filter
     * matches MySQL and PostgreSQL (many NULLs). Columns that are not on the blueprint
     * (an index added later, in schema::table) get no filter: nullability is unknown.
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
            $sql .= ' ON DELETE ' . $foreign->onDelete;
        }

        if ($foreign->onUpdate !== null) {
            $sql .= ' ON UPDATE ' . $foreign->onUpdate;
        }

        return $sql;
    }

    /**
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
     * On SQL Server, a column with a DEFAULT has a constraint (generated name, e.g. DF__tabela__col__4CF5)
     * that blocks DROP COLUMN. Drops that constraint, if it exists, before dropping the column.
     */
    private function compile_drop_default_constraint(string $table, string $column): string
    {
        $alterTable = str_replace("'", "''", 'ALTER TABLE ' . $this->wrap_table($table) . ' DROP CONSTRAINT ');

        return 'DECLARE @df sysname = (SELECT TOP 1 dc.name FROM sys.default_constraints dc'
            . ' INNER JOIN sys.columns c ON c.object_id = dc.parent_object_id AND c.column_id = dc.parent_column_id'
            . ' WHERE dc.parent_object_id = OBJECT_ID(' . $this->quote_string($table) . ')'
            . ' AND c.name = ' . $this->quote_string($column) . ');'
            // EXEC(...) does not accept function calls: the statement is built in a variable first.
            . " DECLARE @drop_df nvarchar(400) = N'" . $alterTable . "' + QUOTENAME(@df);"
            . ' IF @df IS NOT NULL EXEC(@drop_df);';
    }

    /**
     * Drops indexes (and UNIQUE constraints) that use the column before DROP COLUMN, the
     * way MySQL does it automatically. The primary key is never dropped. Uses a simple loop
     * (compatible with SQL Server 2008+, no STRING_AGG).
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
            'foreign' => 'index',
        ];

        $nameType = $map[$type] ?? 'index';

        if ($type === 'foreign') {
            return $blueprint->table . '_' . implode('_', $index) . '_foreign';
        }

        return $this->index_name($blueprint, $index, $nameType);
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

    protected function auto_uuid_default(column_definition $column): ?string
    {
        return 'NEWID()';
    }

    protected function type_enum(column_definition $column): string
    {
        $allowed = $column->attributes['allowed'] ?? [];
        $list    = implode(', ', array_map(fn ($value) => $this->quote_string((string) $value), $allowed));
        $length  = max(1, ...array_map(static fn ($value): int => strlen((string) $value), $allowed ?: ['']));

        return "NVARCHAR({$length}) CHECK (" . $this->wrap($column->name) . " IN ({$list}))";
    }

    protected function type_set(column_definition $column): string
    {
        $this->unsupported('set no SQL Server');
    }
}
