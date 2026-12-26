<?php

namespace MUCRM\engine\eloquent\concerns;

use MUCRM\engine\eloquent\model;

/**
 * Trait decorates_results
 *
 * Methods that run the query and return the result:
 * get(), first(), first_or_fail(), paginate(), exists() and json().
 *
 * Each row becomes an instance of the model, and the relations and
 * counts that were asked for are loaded too.
 *
 * Used only by {@see \MUCRM\engine\eloquent\builder}.
 *
 * Inherited from builder:
 * @property mixed        $db            PDO connection to the database.
 * @property string       $table         Main table of the query.
 * @property string       $modelClass    Model class created for each row.
 * @property string       $primaryKey    Primary key column name.
 * @property array        $columns       Columns selected for the SELECT.
 * @property array        $wheres        Registered WHERE conditions.
 * @property array        $bindings      Values of the ? in the WHERE.
 * @property array        $joins         Registered JOIN clauses.
 * @property string       $order         ORDER BY already in SQL.
 * @property string       $group         GROUP BY already in SQL.
 * @property int|null     $limit         Row limit (LIMIT / TOP N).
 * @property int|null     $offset        Row offset (OFFSET).
 * @property array        $with          Relations to load together with the rows.
 * @property array        $withCounts    Relations to count via with_count().
 * @property bool         $useLock       When true, locks the rows that are read.
 * @property \MUCRM\engine\eloquent\query\grammar $grammar Writes the SQL in the way of the current database.
 *
 * Inherited from builder / builds_queries:
 * @method \MUCRM\engine\eloquent\builder clone_query()         Returns a copy of the query.
 * @method \MUCRM\engine\eloquent\builder limit(int $value)    Sets the row limit.
 * @method array get_final_bindings()                            Returns all the values (including the subqueries').
 * @method \MUCRM\engine\eloquent\builder select(mixed ...$c) Sets the SELECT columns.
 *
 * Inherited from queries_relationships:
 * @method array eager_load_relations(array $models)            Loads the relations of all the models.
 * @method array apply_counts(array $models)                   Puts the relation counts on the models.
 */
trait decorates_results
{
    /**
     * Is there any row that matches the conditions?
     *
     * Asks for only 1 row, so the check is fast.
     *
     * @return bool True when at least one row matches, false otherwise.
     */
    public function exists(): bool
    {
        // With GROUP BY or HAVING the columns must stay as they are: count the groups.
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
        // It only matters whether a row came, so no column is needed (a pivot table may not have a primary key).
        $q->columns        = ['1'];
        $q->selectBindings = [];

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
     * Runs the query and returns all the rows.
     *
     * The grammar writes the SELECT in the way of the database (TOP, ROW_NUMBER or
     * LIMIT/OFFSET, and the lock when lock_for_update() was called). Then each row becomes a
     * model, and the relations and counts that were asked for are loaded.
     *
     * @return \MUCRM\engine\eloquent\relations\collection<int, \stdClass|model>
     * @throws \Exception|\Throwable
     */
    public function get(): \MUCRM\engine\eloquent\relations\collection
    {
        $sql = $this->grammar->compile_select($this) . $this->grammar->compile_lock($this);

        try {
            $stmt = $this->db->prepare($sql);
            $this->bind_values($stmt, $this->get_final_bindings());
            $stmt->execute();

            $results = $stmt->fetchAll(\PDO::FETCH_ASSOC);

            // On SQL Server 2008, pagination needs an extra column with the row number (see
            // sql_server_grammar). It is removed here; in the other cases there is nothing to remove.
            $results = array_map(static function (array $row): array {
                unset($row['__row_num__']);

                return $row;
            }, $results);

            $models = array_map(fn (array $row): object => $this->hydrate_row($row), $results);

            // Marks the models that came in a list: in debug mode, they cannot load a relation on
            // access, because that would run one query per model.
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
                'bindings' => \MUCRM\engine\support\log::bindings($this->bindings),
                'table'    => $this->table,
                'message'  => $e->getMessage(),
            ]);

            $this->reset_builder();

            throw $e;
        }
    }

    /**
     * Returns the first row, or null when there is none.
     *
     * Asks the database for only 1 row.
     *
     * @return model|\stdClass|null
     */
    public function first(): mixed
    {
        $this->limit = 1;

        $sql = $this->grammar->compile_select($this) . $this->grammar->compile_lock($this);

        try {
            $stmt = $this->db->prepare($sql);
            $this->bind_values($stmt, $this->get_final_bindings());
            $stmt->execute();

            $row = $stmt->fetch(\PDO::FETCH_ASSOC);

            if ($row === false) {
                $this->reset_builder();

                return null;
            }

            unset($row['__row_num__']);

            $models = [$this->hydrate_row($row)];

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
                'bindings' => \MUCRM\engine\support\log::bindings($this->bindings),
                'table'    => $this->table,
                'message'  => $e->getMessage(),
            ]);

            $this->reset_builder();

            throw $e;
        }
    }

    /**
     * Runs the query and sends the result as a JSON response.
     *
     * Usage: return post::where('active', true)->limit(5)->json();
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
     * Returns the first row, and throws an error when there is none.
     *
     * Useful in a controller: the error becomes a "404 Not Found" page.
     *
     * @return model|\stdClass
     * @throws \MUCRM\engine\eloquent\model_not_found_exception When no row matches.
     */
    public function first_or_fail()
    {
        $result = $this->first();

        if (!$result) {
            throw new \MUCRM\engine\eloquent\model_not_found_exception("MUCRM Framework: Registro não encontrado para os critérios informados.");
        }

        return $result;
    }

    /**
     * Returns one page of the result.
     * Counts all the rows and gets only the ones of this page (LIMIT and OFFSET).
     *
     * @param int $perPage Rows per page (default: 10, maximum: 100).
     * @param int|null $page Current page. When null, comes from $_GET['page'].
     * @return \MUCRM\engine\eloquent\pagination The rows of the page and the totals.
     */
    public function paginate(int $perPage = 10, ?int $page = null): \MUCRM\engine\eloquent\pagination
    {
        // Current page
        $page = $page ?? (int) ($_GET['page'] ?? 1);
        $page = max(1, $page);

        // Limit of rows per page: the number may come from the URL, and a huge one would use all the memory
        $perPage = max(1, min($perPage, 100));

        // Count on a copy, so the conditions of this query are not changed
        $countBuilder             = $this->clone_query();
        $countBuilder->limit      = null;
        $countBuilder->offset     = null;
        $countBuilder->with       = [];
        $countBuilder->withCounts = [];

        $total = $countBuilder->count_rows();

        // A page after the last one becomes the last one
        $pages = (int) ceil($total / $perPage);

        if ($page > $pages && $pages > 0) {
            $page = $pages;
        }

        // Also order by the primary key: with equal values in the ORDER BY (several items with
        // the same price, for example), the same row could appear on two pages.
        $this->ensure_stable_pagination_order();

        // Get only the rows of this page
        $this->limit  = $perPage;
        $this->offset = ($page - 1) * $perPage;

        // Run the query
        $items = $this->get();

        return new \MUCRM\engine\eloquent\pagination($items, $total, $perPage, $page);
    }

    /**
     * Makes the order of the pages always the same, by also ordering by the primary key.
     *
     * Without this, rows with equal values (several items with the same price) may change
     * places between one page and the next, and some would repeat or be missing.
     */
    protected function ensure_stable_pagination_order(): void
    {
        // With GROUP BY or DISTINCT the primary key may not be accepted in the ORDER BY
        if (!empty($this->group) || $this->distinct) {
            return;
        }

        $pk = $this->primaryKey ?: 'id';

        // DB::table() on a table without that column (a pivot, for example): there is nothing else to order by.
        if ($this->modelClass === \stdClass::class && !$this->table_has_column($pk)) {
            return;
        }

        // With a JOIN, put the table name in front, because the other table may have the same column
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
     * Turns a row from the database into a model (or stdClass, in DB::table()).
     */
    protected function hydrate_row(array $row): object
    {
        $pivot = [];

        if ($this->readsPivot) {
            foreach ($row as $column => $value) {
                if (str_starts_with((string) $column, self::PIVOT_PREFIX)) {
                    $pivot[substr($column, strlen(self::PIVOT_PREFIX))] = $value;
                    unset($row[$column]);
                }
            }
        }

        $record = $this->modelClass === \stdClass::class ? (object) $row : new $this->modelClass($row, true);

        if ($pivot !== [] && $record instanceof model) {
            $record->set_relation('pivot', (object) $pivot);
        }

        return $record;
    }

    /**
     * Does the table have this column? The database is asked only once per table.
     */
    private function table_has_column(string $column): bool
    {
        static $known = [];

        if (!$this->db instanceof \MUCRM\engine\database\connection_proxy) {
            return true;
        }

        $key = $this->db->connection_name() . '|' . $this->table . '|' . $column;

        if (!isset($known[$key])) {
            $rows = $this->db->select($this->grammar->compile_column_exists(), [$this->table, $column]);

            // A migration may still add the column, so only a "yes" is remembered.
            if ($rows === []) {
                return false;
            }

            $known[$key] = true;
        }

        return true;
    }

    /**
     * Clears the query so the builder can be used for another one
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
        $this->readsPivot     = false;

        // The model's global scopes also apply to the next query.
        $this->apply_global_scopes();
    }
}
