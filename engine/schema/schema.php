<?php

namespace MUCRM\engine\schema;

use MUCRM\engine\database\connection;
use MUCRM\engine\schema\grammars\grammar;
use MUCRM\engine\schema\grammars\mysql_grammar;
use MUCRM\engine\schema\grammars\postgresql_grammar;
use MUCRM\engine\schema\grammars\sql_server_grammar;
use Closure;

/**
 * Engine DDL facade (distinct from MUCRM\engine\database\schema, the model base).
 */
final class schema
{
    private static bool $pretending = false;

    /** @var list<string> */
    private static array $pretend_sql = [];

    /**
     * Turns pretend mode on or off: SQL is stored in pretend_sql() instead of
     * being executed. Turning it on or off clears the stored SQL.
     */
    public static function pretend(bool $enabled = true): void
    {
        self::$pretending   = $enabled;
        self::$pretend_sql  = [];
    }

    /**
     * @return list<string>
     */
    public static function pretend_sql(): array
    {
        return self::$pretend_sql;
    }

    /**
     * Creates a table.
     *
     *   schema::create('news', function (blueprint $table) {
     *       $table->id();
     *       $table->string('title');
     *       $table->timestamps();
     *   });
     */
    public static function create(string $table, Closure $callback): void
    {
        $blueprint         = new blueprint($table, 'create');
        $callback($blueprint);
        self::build($blueprint);
    }

    /** Creates the table only if it does not exist yet. */
    public static function create_if_not_exists(string $table, Closure $callback): void
    {
        if (self::has_table($table)) {
            return;
        }

        self::create($table, $callback);
    }

    /** Alias of create_if_not_exists(). */
    public static function createIfNotExists(string $table, Closure $callback): void
    {
        self::create_if_not_exists($table, $callback);
    }

    /**
     * Alters an existing table.
     *
     *   schema::table('users', function (blueprint $table) {
     *       $table->integer('score')->default(0);
     *   });
     */
    public static function table(string $table, Closure $callback): void
    {
        $blueprint = new blueprint($table, 'table');
        $callback($blueprint);
        self::build($blueprint);
    }

    /** Drops the table. */
    public static function drop(string $table): void
    {
        self::build(new blueprint($table, 'drop'));
    }

    /** Drops the table if it exists. */
    public static function drop_if_exists(string $table): void
    {
        self::build(new blueprint($table, 'dropIfExists'));
    }

    /** Alias of drop_if_exists(). */
    public static function dropIfExists(string $table): void
    {
        self::drop_if_exists($table);
    }

    /** Renames the table. */
    public static function rename(string $from, string $to): void
    {
        $blueprint = new blueprint($from, 'rename');
        $blueprint->rename($to);
        self::build($blueprint);
    }

    /** Whether the table exists (SQL Server: dbo; PostgreSQL: current schema). */
    public static function has_table(string $table): bool
    {
        $table  = identifier::assert($table, 'tabela');
        $driver = self::driver();
        $db     = connection::get_instance();

        if ($driver === 'mysql') {
            $rows = $db->select(
                'SELECT 1 AS ok FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1',
                [$table]
            );
        } elseif ($driver === 'pgsql') {
            $rows = $db->select(
                'SELECT 1 AS ok FROM information_schema.tables WHERE table_schema = current_schema() AND table_name = ? LIMIT 1',
                [$table]
            );
        } else {
            $rows = $db->select(
                "SELECT 1 AS ok FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = 'dbo' AND TABLE_NAME = ?",
                [$table]
            );
        }

        return $rows !== [];
    }

    /** Alias of has_table(). */
    public static function hasTable(string $table): bool
    {
        return self::has_table($table);
    }

    /** Whether the column exists on the table (SQL Server: dbo; PostgreSQL: current schema). */
    public static function has_column(string $table, string $column): bool
    {
        $table  = identifier::assert($table, 'tabela');
        $column = identifier::assert($column, 'coluna');
        $driver = self::driver();
        $db     = connection::get_instance();

        if ($driver === 'mysql') {
            $rows = $db->select(
                'SELECT 1 AS ok FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ? LIMIT 1',
                [$table, $column]
            );
        } elseif ($driver === 'pgsql') {
            $rows = $db->select(
                'SELECT 1 AS ok FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ? AND column_name = ? LIMIT 1',
                [$table, $column]
            );
        } else {
            $rows = $db->select(
                "SELECT 1 AS ok FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = 'dbo' AND TABLE_NAME = ? AND COLUMN_NAME = ?",
                [$table, $column]
            );
        }

        return $rows !== [];
    }

    /** Alias of has_column(). */
    public static function hasColumn(string $table, string $column): bool
    {
        return self::has_column($table, $column);
    }

    /**
     * DDL grammar for the driver (mysql, pgsql, sqlsrv, or dblib).
     *
     * @param string|null $driver Driver; default: system.database.default.
     * @throws builder_exception For unsupported drivers.
     */
    public static function get_grammar(?string $driver = null): grammar
    {
        $driver ??= self::driver();

        return match ($driver) {
            'mysql' => new mysql_grammar(),
            'pgsql' => new postgresql_grammar(),
            'sqlsrv', 'dblib' => new sql_server_grammar(),
            default => throw new builder_exception(
                "Schema Builder não suporta o driver [{$driver}]. Use mysql, pgsql ou sqlsrv."
            ),
        };
    }

    /**
     * Table columns in physical order (ORDINAL_POSITION).
     *
     * @return list<string>
     */
    public static function get_columns(string $table): array
    {
        $table  = identifier::assert($table, 'tabela');
        $driver = self::driver();
        $db     = connection::get_instance();

        if ($driver === 'mysql') {
            $rows = $db->select(
                'SELECT column_name AS name FROM information_schema.columns
                 WHERE table_schema = DATABASE() AND table_name = ?
                 ORDER BY ordinal_position',
                [$table]
            );
        } elseif ($driver === 'pgsql') {
            $rows = $db->select(
                'SELECT column_name AS name FROM information_schema.columns
                 WHERE table_schema = current_schema() AND table_name = ?
                 ORDER BY ordinal_position',
                [$table]
            );
        } else {
            $rows = $db->select(
                "SELECT COLUMN_NAME AS name FROM INFORMATION_SCHEMA.COLUMNS
                 WHERE TABLE_SCHEMA = 'dbo' AND TABLE_NAME = ?
                 ORDER BY ORDINAL_POSITION",
                [$table]
            );
        }

        return array_values(array_filter(array_map(
            static fn (object $row): string => (string) ($row->name ?? $row->NAME ?? ''),
            $rows
        )));
    }

    /**
     * Compiles the blueprint without running it (useful in tests).
     *
     * @return list<string>
     */
    public static function compile(blueprint $blueprint, ?string $driver = null): array
    {
        self::prepare_blueprint($blueprint, false);

        return self::get_grammar($driver)->compile($blueprint);
    }

    private static function build(blueprint $blueprint): void
    {
        self::prepare_blueprint($blueprint, !self::$pretending);

        $statements = self::get_grammar()->compile($blueprint);

        if (self::$pretending) {
            self::$pretend_sql = array_merge(self::$pretend_sql, $statements);

            return;
        }

        $db = connection::get_instance();

        foreach ($statements as $sql) {
            $db->unprepared($sql);
        }
    }

    private static function prepare_blueprint(blueprint $blueprint, bool $resolveAgainstDatabase): void
    {
        self::promote_column_indexes($blueprint);

        if ($blueprint->action === 'create') {
            self::reorder_create_columns($blueprint);

            return;
        }

        if ($blueprint->action === 'table') {
            self::resolve_before_modifiers($blueprint, $resolveAgainstDatabase);
        }
    }

    private static function promote_column_indexes(blueprint $blueprint): void
    {
        foreach ($blueprint->columns as $column) {
            if (!empty($column->attributes['unique'])) {
                $blueprint->unique($column->name);
                unset($column->attributes['unique']);
            }

            if (!empty($column->attributes['index'])) {
                $blueprint->index($column->name);
                unset($column->attributes['index']);
            }
        }
    }

    /**
     * In CREATE TABLE the order of columns in the array is the physical order.
     * after/before/first only reorder and are stripped from the SQL.
     */
    private static function reorder_create_columns(blueprint $blueprint): void
    {
        if ($blueprint->columns === []) {
            return;
        }

        /** @var array<string, column_definition> $byName */
        $byName = [];

        foreach ($blueprint->columns as $column) {
            $byName[$column->name] = $column;
        }

        $ordered = [];

        foreach ($blueprint->columns as $column) {
            if (!empty($column->attributes['first'])) {
                array_unshift($ordered, $column->name);
                continue;
            }

            if (!empty($column->attributes['after']) && isset($byName[(string) $column->attributes['after']])) {
                $after = (string) $column->attributes['after'];
                $pos   = array_search($after, $ordered, true);

                if ($pos === false) {
                    $ordered[] = $after;
                    $ordered[] = $column->name;
                } else {
                    array_splice($ordered, $pos + 1, 0, [$column->name]);
                }

                continue;
            }

            if (!empty($column->attributes['before']) && isset($byName[(string) $column->attributes['before']])) {
                $before = (string) $column->attributes['before'];
                $pos    = array_search($before, $ordered, true);

                if ($pos === false) {
                    $ordered[] = $column->name;
                    $ordered[] = $before;
                } else {
                    array_splice($ordered, $pos, 0, [$column->name]);
                }

                continue;
            }

            if (!in_array($column->name, $ordered, true)) {
                $ordered[] = $column->name;
            }
        }

        $ordered = array_values(array_unique($ordered));

        foreach (array_keys($byName) as $name) {
            if (!in_array($name, $ordered, true)) {
                $ordered[] = $name;
            }
        }

        $blueprint->columns = array_map(
            static fn (string $name): column_definition => $byName[$name],
            $ordered
        );

        foreach ($blueprint->columns as $column) {
            unset(
                $column->attributes['after'],
                $column->attributes['before'],
                $column->attributes['first']
            );
        }
    }

    /**
     * MySQL ALTER has no BEFORE — this resolves it to AFTER/FIRST through information_schema.
     */
    private static function resolve_before_modifiers(blueprint $blueprint, bool $resolveAgainstDatabase): void
    {
        foreach ($blueprint->columns as $column) {
            if (empty($column->attributes['before'])) {
                continue;
            }

            $target = (string) $column->attributes['before'];
            unset($column->attributes['before']);

            if (!$resolveAgainstDatabase) {
                // No database (compile/pretend only): becomes AFTER when the target is already in this batch.
                $batchNames = array_map(static fn (column_definition $c): string => $c->name, $blueprint->columns);
                $pos        = array_search($target, $batchNames, true);

                if ($pos === false) {
                    throw new builder_exception(
                        "before('{$target}') em ALTER precisa do banco para resolver a posição. "
                        . "Use after('coluna_anterior') ou rode a migration (não só compile)."
                    );
                }

                if ($pos === 0) {
                    $column->attributes['first'] = true;
                } else {
                    $column->attributes['after'] = $batchNames[$pos - 1];
                }

                continue;
            }

            $existing = self::get_columns($blueprint->table);
            $pos      = array_search($target, $existing, true);

            if ($pos === false) {
                throw new builder_exception(
                    "before('{$target}'): coluna não existe em [{$blueprint->table}]."
                );
            }

            if ($pos === 0) {
                $column->attributes['first'] = true;
            } else {
                $column->attributes['after'] = $existing[$pos - 1];
            }
        }
    }

    private static function driver(): string
    {
        return (string) config('system.database.default');
    }
}
