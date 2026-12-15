<?php

namespace MUCRM\engine\eloquent;

use MUCRM\engine\eloquent\concerns\{aggregates_results, applies_scopes, builds_queries, decorates_results, handles_volume, query_executor, sanitize_identifier};
use MUCRM\engine\support\log;
use PDO;
use stdClass;

/**
 * Eloquent SQL query builder.
 *
 * The builder is the engine behind the ORM. It offers a fluent
 * interface for building complex SQL safely, in an object-oriented way.
 * It supports joins, eager loading, pagination, aggregates, and subqueries.
 */
class builder
{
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
     * Query parameters
     * @var array
     */
    protected $bindings = [];

    /**
     * Bindings of SELECT expressions (select_raw) — they come before the wheres in PDO.
     */
    protected array $selectBindings = [];

    /**
     * Joins
     * @var array
     */
    protected $joins = [];

    /**
     * JOIN bindings (join_raw / left_join_raw). In SQL the JOINs sit between
     * the SELECT and the WHERE, so these values go between selectBindings and bindings.
     */
    protected array $joinBindings = [];

    /**
     * Ordering
     * @var string
     */
    protected $order = "";

    /**
     * Agrupamento
     * @var string
     */
    protected $group = "";

    /**
     * HAVING conditions: each item has 'sql' (with ? in place of the values) and 'boolean' (AND/OR).
     */
    protected array $havings = [];

    /**
     * HAVING bindings. In SQL HAVING comes after WHERE, so these values
     * go after the WHERE bindings.
     */
    protected array $havingBindings = [];

    /**
     * SELECT DISTINCT.
     */
    protected bool $distinct = false;

    /**
     * Row limit
     */
    protected ?int $limit = null;

    /**
     * Row offset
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
     * Relation counts
     * @var array
     */
    protected $withCounts = [];

    /**
     * Columns allowed in the select
     * @var array
     */
    protected $allowedColumns = [];

    /**
     * Whether the query should take a pessimistic lock (SELECT ... FOR UPDATE).
     */
    public bool $useLock = false;

    /**
     * Soft-delete column (e.g. 'deleted_at') when the model uses soft_deletes.
     * null = the table has no soft delete.
     */
    protected ?string $softDeleteColumn = null;

    /**
     * Which rows the query sees: 'active' (only those not deleted),
     * 'with' (all of them), or 'only' (only the deleted ones).
     */
    protected string $softDeleteMode = 'active';

    /**
     * true during force_delete(): destroy() runs DELETE even with soft delete.
     */
    protected bool $forceDeleting = false;

    /**
     * SQL grammar
     * @var \MUCRM\engine\eloquent\query\grammar
     */
    protected $grammar;

    /**
     * Query builder constructor.
     *
     * Starts a new query builder for one table.
     *
     * @param PDO|mixed $db The database connection (PDO).
     * @param string $table The query's main table.
     * @param string $modelClass The model class instantiated when hydrating results.
     */
    public function __construct($db, string $table, string $modelClass = stdClass::class)
    {
        $this->db         = $db;
        $this->table      = $table;
        $this->modelClass = $modelClass;
        $this->grammar    = $this->resolve_grammar($db);
    }

    /**
     * Picks the SQL grammar for the active PDO driver.
     */
    protected function resolve_grammar($db): \MUCRM\engine\eloquent\query\grammar
    {
        // A raw PDO, a named-connection proxy (it knows its own driver), or the default.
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
        // Another table (a belongs_to_many pivot, for example) has neither the soft-delete
        // column nor the model's global-scope columns.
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
     * Returns a new model instance.
     * @return model
     */
    public function get_model(): model
    {
        return new $this->modelClass();
    }

    /**
     * Returns the FQCN of the model attached to this builder.
     *
     * @return string
     */
    public function get_model_class(): string
    {
        return $this->modelClass;
    }

    /**
     * Returns the registered JOINs.
     * @return array
     */
    public function get_joins(): array
    {
        return $this->joins;
    }

    /**
     * Returns the registered GROUP BY clause.
     * @return string
     */
    public function get_group(): string
    {
        return $this->group;
    }

    /**
     * Returns the registered HAVING conditions.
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
     * Returns the registered ORDER BY clause.
     * @return string
     */
    public function get_order(): string
    {
        return $this->order;
    }

    /**
     * Returns the registered WHERE conditions.
     * @return array
     */
    public function get_wheres(): array
    {
        return $this->wheres;
    }

    /**
     * Returns the columns registered for the SELECT.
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
     * Clones the current query builder.
     * Handy for keeping a query's WHERE conditions and running it
     * for counts or pagination without changing the original query.
     *
     * @return builder The cloned builder.
     */
    public function clone_query(): builder
    {
        return clone $this;
    }

    /**
     * Applies a pessimistic lock to the query (SELECT ... FOR UPDATE / WITH UPDLOCK).
     *
     * Use it inside a transaction (DB::transaction) so the
     * row stays locked until COMMIT or ROLLBACK.
     *
     * Exemplo:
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
     * Resets the query's WHERE conditions and bindings for an isolated run (eager loading).
     *
     * @return $this
     */
    public function reset_wheres(): self
    {
        $this->wheres         = [];
        $this->bindings       = [];
        $this->selectBindings = [];

        // Global scopes come back: the relation clears the conditions, not the company scope.
        $this->apply_global_scopes();

        return $this;
    }

    /**
     * Turns soft delete on for this query. Called by a model that uses the soft_deletes trait;
     * from here, SELECT, COUNT, UPDATE, and DELETE skip the deleted rows.
     */
    public function use_soft_deletes(string $column = 'deleted_at'): static
    {
        $this->softDeleteColumn = $column;

        return $this;
    }

    /**
     * Includes soft-deleted rows in the result.
     *
     *   product::with_deleted()->where('name', 'Mesa')->get();
     */
    public function with_deleted(): static
    {
        $this->softDeleteMode = 'with';

        return $this;
    }

    /**
     * Returns only the soft-deleted rows: the trash.
     *
     *   product::only_deleted()->order_by('deleted_at', 'DESC')->get();
     */
    public function only_deleted(): static
    {
        $this->softDeleteMode = 'only';

        return $this;
    }

    /**
     * The soft-delete SQL that goes into the WHERE (no bindings), or '' when
     * the query does not use soft delete or asked for with_deleted().
     */
    public function soft_delete_condition(): string
    {
        if ($this->softDeleteColumn === null || $this->softDeleteMode === 'with') {
            return '';
        }

        // Qualified with the table: still correct when the query has a JOIN.
        $column = $this->sanitize_identifier($this->table . '.' . $this->softDeleteColumn);

        return $this->softDeleteMode === 'only' ? "{$column} IS NOT NULL" : "{$column} IS NULL";
    }

    /**
     * Undoes the soft delete of the query's rows (deleted_at goes back to NULL).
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
     * Really deletes (DELETE), even on a table with soft delete.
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
     * Whether this query uses soft delete.
     */
    public function uses_soft_deletes(): bool
    {
        return $this->softDeleteColumn !== null;
    }

    /**
     * Makes sure the method is only used on a model with soft delete.
     */
    protected function require_soft_deletes(string $method): void
    {
        if ($this->softDeleteColumn === null) {
            throw new \LogicException("{$method}() exige um model com a trait soft_deletes ({$this->modelClass}).");
        }
    }

}
