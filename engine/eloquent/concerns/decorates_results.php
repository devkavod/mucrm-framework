<?php

namespace MUCRM\engine\eloquent\concerns;

use MUCRM\engine\eloquent\model;

/**
 * Trait decorates_results
 *
 * Final execution methods for the query builder:
 * get(), first(), first_or_fail(), paginate(), and exists().
 *
 * Hydrates PDO rows into instances of the configured model,
 * and runs eager loading and relationship counts when asked.
 *
 * Used only by {@see \MUCRM\engine\eloquent\builder}.
 *
 * Inherited from builder:
 * @property mixed        $db            PDO connection to the database.
 * @property string       $table         Main table of the query.
 * @property string       $modelClass    FQCN of the model class used for hydration.
 * @property string       $primaryKey    Primary key column name.
 * @property array        $columns       Columns selected for the SELECT.
 * @property array        $wheres        Registered WHERE conditions.
 * @property array        $bindings      Parameters bound to the WHERE conditions.
 * @property array        $joins         Registered JOIN clauses.
 * @property string       $order         Compiled ORDER BY clause.
 * @property string       $group         Compiled GROUP BY clause.
 * @property int|null     $limit         Row limit (LIMIT / TOP N).
 * @property int|null     $offset        Row offset (OFFSET).
 * @property array        $with          Relations for eager loading.
 * @property array        $withCounts    Relations to count via with_count().
 * @property bool         $useLock       When true, emits a pessimistic lock clause.
 * @property \MUCRM\engine\eloquent\query\grammar $grammar Active SQL grammar.
 *
 * Inherited from builder / builds_queries:
 * @method \MUCRM\engine\eloquent\builder clone_query()         Clones the builder, keeping the current state.
 * @method \MUCRM\engine\eloquent\builder limit(int $value)    Sets the row limit.
 * @method array get_final_bindings()                            Returns every binding (including subqueries).
 * @method \MUCRM\engine\eloquent\builder select(mixed ...$c) Sets the SELECT columns.
 *
 * Inherited from queries_relationships:
 * @method array eager_load_relations(array $models)            Loads relations via eager loading.
 * @method array apply_counts(array $models)                   Injects relation counts into the models.
 */
trait decorates_results
{
    /**
     * Whether any row matches the query conditions.
     *
     * Runs the query limited to 1 row, so an existence check stays cheap.
     *
     * @return bool True when at least one row matches, false otherwise.
     */
    public function exists(): bool
    {
        // With GROUP BY or HAVING the columns cannot be swapped for the primary key: count the groups.
        if ($this->group !== '' || $this->havings !== []) {
            return $this->clone_query()->count() > 0;
        }

        $q             = $this->clone_query();
        $q->limit      = 1;
        $q->offset     = null;
        $q->order      = '';
        $q->group      = '';
        $q->with       = [];
        $q->withCounts = [];
        // Sanitize here: compile_columns expects identifiers already wrapped ([col] / `col`).
        // With a JOIN the primary key is qualified, otherwise the column is ambiguous (as in count()).
        $pk         = empty($this->joins) ? $this->primaryKey : $this->table . '.' . $this->primaryKey;
        $q->columns = [$this->sanitize_identifier($pk)];

        $sql = $q->grammar->compile_select($q);

        try {
            $stmt = $q->db->prepare($sql);
            $stmt->execute($q->get_final_bindings());

            return (bool) $stmt->fetchColumn();
        } catch (\Throwable $e) {
            \MUCRM\engine\support\log::error('builder@exists falhou', [
                'sql'     => $sql,
                'table'   => $this->table,
                'message' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    /**
     * Runs the final SQL statement and returns every result.
     *
     * Compiles the SELECT through the grammar (TOP/ROW_NUMBER for SQL Server 2008,
     * or LIMIT/OFFSET for MySQL), appends the pessimistic lock when lock_for_update()
     * is on, turns the PDO arrays into model instances, and runs
     * eager loading and relationship counts.
     *
     * @return \MUCRM\engine\eloquent\relations\collection<int, \stdClass|model>
     * @throws \Exception|\Throwable
     */
    public function get(): \MUCRM\engine\eloquent\relations\collection
    {
        $sql = $this->grammar->compile_select($this) . $this->grammar->compile_lock($this);

        try {
            $stmt = $this->db->prepare($sql);

            $finalBindings = $this->get_final_bindings();

            foreach ($finalBindings as $index => $value) {
                $paramIndex = $index + 1;

                if (is_int($value)) {
                    $stmt->bindValue($paramIndex, $value, \PDO::PARAM_INT);
                } elseif (is_bool($value)) {
                    $stmt->bindValue($paramIndex, $value ? 1 : 0, \PDO::PARAM_INT);
                } elseif (is_null($value)) {
                    $stmt->bindValue($paramIndex, null, \PDO::PARAM_NULL);
                } else {
                    $stmt->bindValue($paramIndex, $value, \PDO::PARAM_STR);
                }
            }

            $stmt->execute();

            $results = $stmt->fetchAll(\PDO::FETCH_ASSOC);

            // Drops the control column injected by ROW_NUMBER() in sql_server_grammar
            // when pagination goes through a subquery (SQL Server 2008+).
            // No effect on MySQL or on queries without pagination (the key simply is not there).
            $results = array_map(static function (array $row): array {
                unset($row['__row_num__']);

                return $row;
            }, $results);

            $modelClass = $this->modelClass;
            $models     = array_map(function ($attributes) use ($modelClass) {
                return ($modelClass === \stdClass::class) ? (object) $attributes : new $modelClass($attributes, true);
            }, $results);

            // Models from a list: in debug mode lazy loading on them is blocked (N+1).
            if (count($models) > 1) {
                foreach ($models as $model) {
                    if ($model instanceof \MUCRM\engine\eloquent\model) {
                        $model->mark_batch_hydrated();
                    }
                }
            }

            if (!empty($this->with) && !empty($models)) {
                $models = $this->eager_load_relations($models);
            }

            if (!empty($this->withCounts) && !empty($models)) {
                $models = $this->apply_counts($models);
            }

            $this->reset_builder();

            return new \MUCRM\engine\eloquent\relations\collection($models);
        } catch (\Throwable $e) {
            \MUCRM\engine\support\log::error('builder@get falhou', [
                'sql'      => $sql,
                'bindings' => $this->bindings,
                'table'    => $this->table,
                'message'  => $e->getMessage(),
            ]);

            $this->reset_builder();

            throw $e;
        }
    }

    /**
     * Runs the query with LIMIT 1 and returns the first row from a single fetch().
     *
     * Avoids loading a full collection into memory — uses PDO::fetch() directly.
     *
     * @return model|\stdClass|null
     */
    public function first(): mixed
    {
        $this->limit = 1;

        $sql = $this->grammar->compile_select($this) . $this->grammar->compile_lock($this);

        try {
            $stmt = $this->db->prepare($sql);

            $finalBindings = $this->get_final_bindings();

            foreach ($finalBindings as $index => $value) {
                $paramIndex = $index + 1;

                if (is_int($value)) {
                    $stmt->bindValue($paramIndex, $value, \PDO::PARAM_INT);
                } elseif (is_bool($value)) {
                    $stmt->bindValue($paramIndex, $value ? 1 : 0, \PDO::PARAM_INT);
                } elseif (is_null($value)) {
                    $stmt->bindValue($paramIndex, null, \PDO::PARAM_NULL);
                } else {
                    $stmt->bindValue($paramIndex, $value, \PDO::PARAM_STR);
                }
            }

            $stmt->execute();

            $row = $stmt->fetch(\PDO::FETCH_ASSOC);

            if ($row === false) {
                $this->reset_builder();

                return null;
            }

            unset($row['__row_num__']);

            $modelClass = $this->modelClass;
            $model      = ($modelClass === \stdClass::class)
                ? (object) $row
                : new $modelClass($row, true);

            $models = [$model];

            if (!empty($this->with)) {
                $models = $this->eager_load_relations($models);
            }

            if (!empty($this->withCounts)) {
                $models = $this->apply_counts($models);
            }

            $this->reset_builder();

            return $models[0] ?? null;
        } catch (\Throwable $e) {
            \MUCRM\engine\support\log::error('builder@first falhou', [
                'sql'      => $sql,
                'bindings' => $this->bindings,
                'table'    => $this->table,
                'message'  => $e->getMessage(),
            ]);

            $this->reset_builder();

            throw $e;
        }
    }

    /**
     * Runs the query, serializes the result as JSON, and sends the HTTP response.
     *
     * Uso: return post::where('active', true)->limit(5)->json();
     *
     * @param int   $code    HTTP status code (default 200).
     * @param array $headers Extra headers.
     * @return never
     */
    public function json(int $code = 200, array $headers = []): never
    {
        $results = $this->get();

        request()->json($results, $code, $headers);
    }

    /**
     * Fetches the first row, and throws when the query finds nothing.
     *
     * Handy for sending a "404 Not Found" page straight from a controller.
     *
     * @return model|\stdClass The instance that was found.
     * @throws \Exception When no row matches the search.
     */
    public function first_or_fail()
    {
        $result = $this->first();

        if (!$result) {
            throw new \Exception("MUCRM Game Framework: Registro não encontrado para os critérios informados.");
        }

        return $result;
    }

    /**
     * Paginates the query results.
     * Counts the rows and applies LIMIT and OFFSET.
     *
     * @param int $perPage Rows per page (default: 10).
     * @param int|null $page Current page. When null, taken from $_GET['page'].
     * @return \MUCRM\engine\eloquent\pagination Pagination object with the items and metadata.
     */
    public function paginate(int $perPage = 10, ?int $page = null): \MUCRM\engine\eloquent\pagination
    {
        // Current page
        $page = $page ?? (int) ($_GET['page'] ?? 1);
        $page = max(1, $page);

        // Cap against a memory DoS (perPage coming from the query string)
        $perPage = max(1, min($perPage, 100));

        // Clone the builder to count totals without losing the current WHEREs
        $countBuilder             = $this->clone_query();
        $countBuilder->limit      = null;
        $countBuilder->offset     = null;
        $countBuilder->with       = [];
        $countBuilder->withCounts = [];

        $total = $countBuilder->count();

        // Clamp the page so a page that does not exist is not requested
        $pages = (int) ceil($total / $perPage);

        if ($page > $pages && $pages > 0) {
            $page = $pages;
        }

        // Stable tie-break on the primary key: the same row does not land on two pages
        // when ORDER BY values repeat (several items with the same price, for example).
        $this->ensure_stable_pagination_order();

        // Apply the limits so only this page's rows are fetched
        $this->limit  = $perPage;
        $this->offset = ($page - 1) * $perPage;

        // Run the query
        $items = $this->get();

        return new \MUCRM\engine\eloquent\pagination($items, $total, $perPage, $page);
    }

    /**
     * Makes the pagination ORDER BY deterministic.
     *
     * Without a unique tie-break, the database can reorder ties
     * (several items with the same price) and repeat or skip rows between pages.
     */
    protected function ensure_stable_pagination_order(): void
    {
        // With GROUP BY or DISTINCT the primary key may not be valid in the ORDER BY clause
        if (!empty($this->group) || $this->distinct) {
            return;
        }

        $pk = $this->primaryKey ?: 'id';

        // With a JOIN, qualify the column so it is not ambiguous
        $column = !empty($this->joins)
            ? "{$this->table}.{$pk}"
            : $pk;

        $qualified = $this->sanitize_identifier("{$this->table}.{$pk}");
        $simple    = $this->sanitize_identifier($pk);

        if ($this->order !== '') {
            $alreadyOrdered = preg_match(
                '/(?:ORDER BY|,)\s+(?:' . preg_quote($qualified, '/') . '|' . preg_quote($simple, '/') . ')\s+(?:ASC|DESC)/i',
                $this->order
            );

            if ($alreadyOrdered) {
                return;
            }
        }

        $this->order_by($column, 'ASC');
    }

    /**
     * Clears the builder state for the next query
     */
    protected function reset_builder(): void
    {
        $this->columns        = ["*"];
        $this->wheres         = [];
        $this->bindings       = [];
        $this->selectBindings = [];
        $this->joins          = [];
        $this->joinBindings   = [];
        $this->order          = "";
        $this->group          = "";
        $this->havings        = [];
        $this->havingBindings = [];
        $this->distinct       = false;
        $this->limit          = null;
        $this->offset         = null;
        $this->with           = [];
        $this->withCounts     = [];
        $this->useLock        = false;

        // The cleared query still has the model's global scopes.
        $this->apply_global_scopes();
    }
}
