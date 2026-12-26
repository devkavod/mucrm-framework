<?php

namespace MUCRM\engine\schema;

use MUCRM\engine\database\connection;
use MUCRM\engine\database\connection_proxy;
use MUCRM\engine\schema\grammars\grammar;
use MUCRM\engine\schema\grammars\mysql_grammar;
use MUCRM\engine\schema\grammars\postgresql_grammar;
use MUCRM\engine\schema\grammars\sql_server_grammar;
use Closure;

/**
 * Creates, changes and drops tables. Used in the migrations.
 * (MUCRM\engine\database\schema is another class: the base of the models.)
 */
final class schema
{
    private static bool $pretending = false;

    /** @var list<string> SQL kept while pretend mode is on. */
    private static array $pretend_sql = [];

    /**
     * Turns pretend mode on or off. While it is on, the SQL is kept in pretend_sql() and does not
     * run, and neither do writes made with DB, the query builder or a model (reads still
     * run). Turning it on or off clears the SQL that was kept.
     */
    public static function pretend(bool $enabled = true): void
    {
        self::$pretending   = $enabled;
        self::$pretend_sql  = [];

        connection_proxy::pretend($enabled ? static function (string $sql): void {
            self::$pretend_sql[] = $sql;
        } : null);
    }

    /**
     * The SQL kept while pretend mode is on.
     *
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

    /** The same as create_if_not_exists(). */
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

    /** The same as drop_if_exists(). */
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

    /** Does the table exist? (SQL Server: looks in dbo; PostgreSQL: in the current schema.) */
    public static function has_table(string $table): bool
    {
        $table  = identifier::assert($table, 'tabela');
        $driver = self::driver();
        $db     = connection::get_instance();

        if ($driver === 'mysql') {
            $rows = $db->select(
                'SELECT 1 AS ok FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1',
                [$table],
                true
            );
        } elseif ($driver === 'pgsql') {
            $rows = $db->select(
                'SELECT 1 AS ok FROM information_schema.tables WHERE table_schema = current_schema() AND table_name = ? LIMIT 1',
                [$table],
                true
            );
        } else {
            $rows = $db->select(
                "SELECT 1 AS ok FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = 'dbo' AND TABLE_NAME = ?",
                [$table],
                true
            );
        }

        return $rows !== [];
    }

    /** The same as has_table(). */
    public static function hasTable(string $table): bool
    {
        return self::has_table($table);
    }

    /** Does the table have this column? (SQL Server: looks in dbo; PostgreSQL: in the current schema.) */
    public static function has_column(string $table, string $column): bool
    {
        $table  = identifier::assert($table, 'tabela');
        $column = identifier::assert($column, 'coluna');
        $driver = self::driver();
        $db     = connection::get_instance();

        if ($driver === 'mysql') {
            $rows = $db->select(
                'SELECT 1 AS ok FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ? LIMIT 1',
                [$table, $column],
                true
            );
        } elseif ($driver === 'pgsql') {
            $rows = $db->select(
                'SELECT 1 AS ok FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ? AND column_name = ? LIMIT 1',
                [$table, $column],
                true
            );
        } else {
            $rows = $db->select(
                "SELECT 1 AS ok FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = 'dbo' AND TABLE_NAME = ? AND COLUMN_NAME = ?",
                [$table, $column],
                true
            );
        }

        return $rows !== [];
    }

    /** The same as has_column(). */
    public static function hasColumn(string $table, string $column): bool
    {
        return self::has_column($table, $column);
    }

    /**
     * The grammar (what writes the SQL) of the driver: mysql, pgsql, sqlsrv, or dblib.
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
     * Names of the table's columns, in the order they have in the database.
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
                [$table],
                true
            );
        } elseif ($driver === 'pgsql') {
            $rows = $db->select(
                'SELECT column_name AS name FROM information_schema.columns
                 WHERE table_schema = current_schema() AND table_name = ?
                 ORDER BY ordinal_position',
                [$table],
                true
            );
        } else {
            $rows = $db->select(
                "SELECT COLUMN_NAME AS name FROM INFORMATION_SCHEMA.COLUMNS
                 WHERE TABLE_SCHEMA = 'dbo' AND TABLE_NAME = ?
                 ORDER BY ORDINAL_POSITION",
                [$table],
                true
            );
        }

        return array_values(array_filter(array_map(
            static fn (object $row): string => (string) ($row->name ?? $row->NAME ?? ''),
            $rows
        )));
    }

    /**
     * Returns the SQL of the blueprint without running it (useful in tests).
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

        $db  = connection::get_instance();
        $run = static function () use ($db, $statements): void {
            foreach ($statements as $sql) {
                $db->unprepared($sql);
            }
        };

        // On SQL Server, change() is several commands (default, type, CHECK): either all run or none does.
        if (!self::changes_column($blueprint) || !in_array($db->driver_name(), ['sqlsrv', 'dblib'], true)) {
            $run();

            return;
        }

        try {
            $db->transaction($run);
        } catch (\PDOException $e) {
            // Errors 5074 and 4922: an index, key, or constraint uses the column.
            // pdo_dblib does not give the number, only the text.
            if (!in_array((int) ($e->errorInfo[1] ?? 0), [5074, 4922], true)
                && preg_match('/ALTER TABLE ALTER COLUMN .+ (access this column|acessam esta coluna)/s', $e->getMessage()) !== 1) {
                throw $e;
            }

            throw new builder_exception(
                "change() em [{$blueprint->table}]: o SQL Server não altera uma coluna usada por índice, chave ou constraint. "
                . 'Remova antes, em outro schema::table() (drop_index(), drop_unique(), drop_foreign() ou drop_primary()), e crie de novo depois. '
                . 'Erro do banco: ' . $e->getMessage(),
                0,
                $e
            );
        }
    }

    private static function changes_column(blueprint $blueprint): bool
    {
        foreach ($blueprint->columns as $column) {
            if ($column->change) {
                return true;
            }
        }

        return false;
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
                $name = $column->attributes['index'];
                $blueprint->index($column->name, is_string($name) ? $name : null);
                unset($column->attributes['index']);
            }
        }
    }

    /**
     * Puts the columns in the order asked by after(), before() and first(). In CREATE TABLE the
     * columns are created in the order of the list, so these settings do not go into the SQL.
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
     * MySQL does not have BEFORE in ALTER TABLE: finds the column that comes before the
     * target (in information_schema) and uses AFTER, or FIRST when there is none.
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
                // Without the database (compile and pretend): uses AFTER if the target is among the columns of this blueprint.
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
        $default = (string) config('system.database.default');

        // The default can also be the name of a connection in system.database.connections.
        return (string) (config("system.database.connections.{$default}.driver") ?? $default);
    }
}
