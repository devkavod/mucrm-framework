<?php

namespace MUCRM\engine\eloquent;

use MUCRM\engine\eloquent\concerns\{aggregates_results, applies_scopes, builds_queries, decorates_results, handles_volume, query_executor, sanitize_identifier};
use MUCRM\engine\support\log;
use PDO;
use stdClass;

/**
 * Builds and runs SQL queries.
 *
 * The models use this class for everything they ask the database. Each method adds a piece
 * to the query (where, join, order_by...) and get(), first() or count() run it.
 * It also does pagination, sums and averages, subqueries, and loads relations.
 */
class builder
{
    /** Name of the conditions that a relation adds to get only the rows of one parent (see mark_parent_link()). */
    public const PARENT_LINK = 'mucrm:parent';

    /** Start of the names given to the pivot (middle table) columns read by with_pivot(). */
    public const PIVOT_PREFIX = 'mucrm_pivot_';

    use builds_queries;
    use decorates_results;
    use sanitize_identifier;
    use query_executor;
    use aggregates_results;
    use handles_volume;
    use applies_scopes;

    /**
     * Database connection
     * @var mixed
     */
    protected $db;

    /**
     * Table name
     * @var string
     */
    protected $table;

    /**
     * Model class
     * @var string
     */
    protected $modelClass;

    /**
     * Query columns
     * @var array
     */
    protected $columns = ["*"];

    /**
     * Query conditions
     * @var array
     */
    protected $wheres = [];

    /**
     * Values that go in place of each ? of the WHERE
     * @var array
     */
    protected $bindings = [];

    /**
     * Values of the ? in select_raw(). They are sent first, because the SELECT comes before the WHERE.
     */
    protected array $selectBindings = [];

    /**
     * Joins
     * @var array
     */
    protected $joins = [];

    /**
     * Values of the ? in join_raw() and left_join_raw(). In the SQL the JOINs are between
     * the SELECT and the WHERE, so these values go between selectBindings and bindings.
     */
    protected array $joinBindings = [];

    /**
     * Ordering
     * @var string
     */
    protected $order = "";

    /**
     * GROUP BY of the query
     * @var string
     */
    protected $group = "";

    /**
     * HAVING conditions (filters applied after the GROUP BY): each item has 'sql' (with ? in place of the values) and 'boolean' (AND/OR).
     */
    protected array $havings = [];

    /**
     * Values of the ? in the HAVING. In the SQL it comes after the WHERE, so these values
     * go after the WHERE ones.
     */
    protected array $havingBindings = [];

    /**
     * true for SELECT DISTINCT (no repeated rows).
     */
    protected bool $distinct = false;

    /**
     * Maximum number of rows (LIMIT)
     */
    protected ?int $limit = null;

    /**
     * How many rows to skip (OFFSET)
     */
    protected ?int $offset = null;

    /**
     * Primary key column
     * @var string
     */
    protected $primaryKey = 'id';

    /**
     * Relations to load
     * @var array
     */
    protected $with = [];

    /**
     * Relations to count (with_count)
     * @var array
     */
    protected $withCounts = [];

    /**
     * Columns allowed in the select
     * @var array
     */
    protected $allowedColumns = [];

    /**
     * true to lock the rows that are read until the transaction ends (SELECT ... FOR UPDATE).
     */
    public bool $useLock = false;

    /**
     * Column that marks a row as deleted without removing it (e.g. 'deleted_at'), when the model
     * uses soft_deletes. null = the rows are really removed.
     */
    protected ?string $softDeleteColumn = null;

    /** true after with_pivot(): the pivot columns leave the row and go to $model->pivot. */
    protected bool $readsPivot = false;

    /**
     * Which rows the query sees: 'active' (only those not deleted),
     * 'with' (all of them), or 'only' (only the deleted ones).
     */
    protected string $softDeleteMode = 'active';

    /**
     * true during force_delete(): destroy() really removes the row, even with soft delete.
     */
    protected bool $forceDeleting = false;

    /**
     * Object that writes the SQL in the way of the current database
     * @var \MUCRM\engine\eloquent\query\grammar
     */
    protected $grammar;

    /**
     * Creates the query builder.
     *
     * Starts a new query builder for one table.
     *
     * @param PDO|mixed $db The database connection (PDO).
     * @param string $table The query's main table.
     * @param string $modelClass The model class created for each row of the result.
     */
    public function __construct($db, string $table, string $modelClass = stdClass::class)
    {
        $this->db         = $db;
        $this->table      = $table;
        $this->modelClass = $modelClass;
        $this->grammar    = $this->resolve_grammar($db);
    }

    /**
     * Chooses the SQL grammar (what writes the SQL) for the connection's driver.
     */
    protected function resolve_grammar($db): \MUCRM\engine\eloquent\query\grammar
    {
        // The driver comes from the PDO, from the proxy of a named connection, or from the default connection.
        $driver = match (true) {
            $db instanceof PDO                    => $db->getAttribute(PDO::ATTR_DRIVER_NAME),
            method_exists($db, 'driver_name')     => $db->driver_name(),
            default                               => config('system.database.default'),
        };

        return match ($driver) {
            'mysql' => new \MUCRM\engine\eloquent\query\mysql_grammar(),
            'pgsql' => new \MUCRM\engine\eloquent\query\postgre_grammar(),
            'sqlsrv', 'dblib' => new \MUCRM\engine\eloquent\query\sql_server_grammar(),
            default => throw new \Exception("grammar não suportado para driver {$driver}"),
        };
    }

    /**
     * Sets the table for the builder.
     * @param string $table
     * @return builder
     */
    public function table(string $table): builder
    {
        // Another table (a belongs_to_many pivot, for example) does not have the soft-delete
        // column or the columns used by the model's global scopes.
        if ($table !== $this->table) {
            $this->softDeleteColumn = null;
            $this->remove_global_scopes(null);
            $this->globalScopes = [];
        }

        $this->table = $table;

        return $this;
    }

    /**
     * Returns the table name.
     * @return string
     */
    public function get_table(): string
    {
        return $this->table;
    }

    /**
     * Returns a new, empty instance of the model.
     * @return model
     */
    public function get_model(): model
    {
        return new $this->modelClass();
    }

    /**
     * Returns the full class name of the model used by this query.
     *
     * @return string
     */
    public function get_model_class(): string
    {
        return $this->modelClass;
    }

    /**
     * Returns the JOINs of the query.
     * @return array
     */
    public function get_joins(): array
    {
        return $this->joins;
    }

    /**
     * Returns the GROUP BY of the query.
     * @return string
     */
    public function get_group(): string
    {
        return $this->group;
    }

    /**
     * Returns the HAVING conditions.
     * @return array<int, array{sql: string, boolean: string}>
     */
    public function get_havings(): array
    {
        return $this->havings;
    }

    /**
     * Whether the query uses SELECT DISTINCT.
     */
    public function is_distinct(): bool
    {
        return $this->distinct;
    }

    /**
     * Returns the ORDER BY of the query.
     * @return string
     */
    public function get_order(): string
    {
        return $this->order;
    }

    /**
     * Returns the WHERE conditions.
     * @return array
     */
    public function get_wheres(): array
    {
        return $this->wheres;
    }

    /**
     * Returns the columns of the SELECT.
     * @return array
     */
    public function get_columns(): array
    {
        return $this->columns;
    }

    /**
     * Returns the row limit (LIMIT).
     * @return int|null
     */
    public function get_limit(): ?int
    {
        return $this->limit;
    }

    /**
     * Returns the row offset (OFFSET).
     * @return int|null
     */
    public function get_offset(): ?int
    {
        return $this->offset;
    }

    /**
     * Returns a copy of this query. Useful to count or paginate with the same
     * WHERE conditions without changing the original query.
     *
     * @return builder The cloned builder.
     */
    public function clone_query(): builder
    {
        return clone $this;
    }

    /**
     * Runs $callback in a transaction of this query's connection or, when one is
     * already open, in a savepoint (a point to go back to inside it).
     *
     * @internal
     */
    public function run_in_transaction(callable $callback): mixed
    {
        if ($this->db instanceof \MUCRM\engine\database\connection_proxy) {
            return $this->db->transaction($callback);
        }

        // A plain PDO (used in unit tests) does not know how to open savepoints.
        if ($this->db->inTransaction()) {
            return $callback();
        }

        $this->db->beginTransaction();

        try {
            $result = $callback();
            $this->db->commit();

            return $result;
        } catch (\Throwable $e) {
            $this->db->rollBack();

            throw $e;
        }
    }

    /**
     * Adds the pivot columns to the SELECT (belongs_to_many::with_pivot()).
     *
     * @internal
     */
    public function select_pivot(string $table, array $columns): static
    {
        foreach ($columns as $column) {
            $this->columns[] = $this->sanitize_identifier("{$table}.{$column} as " . self::PIVOT_PREFIX . $column);
        }

        $this->columns    = array_values(array_unique($this->columns));
        $this->readsPivot = true;

        return $this;
    }

    /**
     * Locks the rows that are read, so other transactions wait to change them (SELECT ... FOR UPDATE / WITH UPDLOCK).
     *
     * Use it inside a transaction (DB::transaction): the rows stay locked until the end of it
     * (COMMIT or ROLLBACK).
     *
     * Example:
     *   DB::transaction(function () {
     *       $order = donation::where('id', $id)->lock_for_update()->first();
     *       $order->update(['status' => 'approved']);
     *   });
     *
     * @return static
     */
    public function lock_for_update(): static
    {
        if (!$this->db->inTransaction()) {
            log::warning(
                'lockForUpdate() chamado fora de uma transação. O lock não terá efeito.'
            );
        }

        $this->useLock = true;

        return $this;
    }

    /**
     * Clears the WHERE conditions and their values, to run the relation's query for several parents at once.
     *
     * @return $this
     */
    public function reset_wheres(): self
    {
        $this->wheres         = [];
        $this->bindings       = [];
        $this->selectBindings = [];

        // The global scopes come back: only the relation's conditions are cleared, not the company filter.
        $this->apply_global_scopes();

        return $this;
    }

    /**
     * Turns on soft delete for this query (deleted rows are only marked). Called by a model that uses
     * soft_deletes: from here on, SELECT, COUNT, UPDATE, and DELETE ignore the deleted rows.
     */
    public function use_soft_deletes(string $column = 'deleted_at'): static
    {
        $this->softDeleteColumn = $column;

        return $this;
    }

    /**
     * Also returns the rows marked as deleted.
     *
     *   product::with_deleted()->where('name', 'Mesa')->get();
     */
    public function with_deleted(): static
    {
        $this->softDeleteMode = 'with';

        return $this;
    }

    /**
     * Returns only the rows marked as deleted (the trash).
     *
     *   product::only_deleted()->order_by('deleted_at', 'DESC')->get();
     */
    public function only_deleted(): static
    {
        $this->softDeleteMode = 'only';

        return $this;
    }

    /**
     * The SQL condition that hides the deleted rows, or '' when
     * the query does not use soft delete or with_deleted() was called.
     */
    public function soft_delete_condition(): string
    {
        if ($this->softDeleteColumn === null || $this->softDeleteMode === 'with') {
            return '';
        }

        // With the table name in front, the column is still found when the query has a JOIN.
        $column = $this->sanitize_identifier($this->table . '.' . $this->softDeleteColumn);

        return $this->softDeleteMode === 'only' ? "{$column} IS NOT NULL" : "{$column} IS NULL";
    }

    /**
     * Brings back the rows marked as deleted (deleted_at goes back to NULL).
     *
     *   product::only_deleted()->where('category_id', 3)->restore();
     */
    public function restore(): bool
    {
        $this->require_soft_deletes('restore');

        if ($this->softDeleteMode === 'active') {
            $this->softDeleteMode = 'with';
        }

        return $this->update([$this->softDeleteColumn => null]);
    }

    /**
     * Really removes the rows (DELETE), even on a table with soft delete.
     *
     *   product::only_deleted()->where('deleted_at', '<', '2026-01-01')->force_delete();
     */
    public function force_delete($id = null): bool
    {
        $this->forceDeleting = true;

        try {
            return $this->destroy($id);
        } finally {
            $this->forceDeleting = false;
        }
    }

    /**
     * Does this query use soft delete?
     */
    public function uses_soft_deletes(): bool
    {
        return $this->softDeleteColumn !== null;
    }

    /**
     * Throws an error if the model does not use soft delete.
     */
    protected function require_soft_deletes(string $method): void
    {
        if ($this->softDeleteColumn === null) {
            throw new \LogicException("{$method}() exige um model com a trait soft_deletes ({$this->modelClass}).");
        }
    }

}
