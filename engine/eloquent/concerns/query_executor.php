<?php

namespace MUCRM\engine\eloquent\concerns;

/**
 * Trait query_executor
 *
 * Commands that read and write in the database:
 * INSERT, UPDATE, DELETE, COUNT, SELECT by primary key (find), increment and decrement.
 *
 * When the SQL fails, they throw an exception.
 *
 * Used only by {@see \MUCRM\engine\eloquent\builder}.
 *
 * Inherited from builder:
 * @property mixed        $db          Database connection.
 * @property string       $table       Main table of the query.
 * @property string       $primaryKey  Primary key column name.
 * @property array        $wheres      Registered WHERE conditions.
 * @property array        $bindings    Values of the ? in the WHERE.
 * @property array        $joinBindings Values of the ? in the JOINs (join_raw / left_join_raw).
 * @property string       $modelClass  Model class created for each row.
 * @property array        $columns     Columns selected in the SELECT.
 * @property array        $with        Relations to load together with the rows.
 * @property array        $withCounts  Relations to count via with_count().
 * @property \MUCRM\engine\eloquent\query\grammar $grammar Writes the SQL in the way of the current database.
 * @property ?string      $softDeleteColumn Column that marks a row as deleted (null = the row is really removed).
 * @property bool         $forceDeleting    true during force_delete().
 *
 * Inherited from builder / builds_queries:
 * @method bool uses_soft_deletes()                              Whether the query uses soft delete.
 * @method \MUCRM\engine\eloquent\builder where(mixed $col, mixed $op, mixed $val)  Adds a WHERE.
 * @method \MUCRM\engine\eloquent\builder clone_query()         Returns a copy of the query.
 * @method array get_final_bindings()                            Returns all the values.
 * @method \MUCRM\engine\eloquent\builder select(mixed ...$c) Sets the SELECT columns.
 * @method \MUCRM\engine\eloquent\builder limit(int $value)    Sets the row limit.
 *
 * Inherited from sanitize_identifier:
 * @method string sanitize_identifier(string $value)           Quotes a table or column name safely.
 */
trait query_executor
{
    /**
     * Says which column is the primary key.
     * @param string $key
     * @return \MUCRM\engine\eloquent\builder
     */
    public function set_primary_key(string $key): \MUCRM\engine\eloquent\builder
    {
        $this->primaryKey = $key;

        return $this;
    }

    /**
    * Chooses the columns of the SELECT.
    * @param mixed ...$columns
    * @return self
    */
    public function select(...$columns): self
    {
        $finalColumns = [];

        foreach ($columns as $column) {
            if ($column instanceof \MUCRM\engine\eloquent\query\expression) {
                $finalColumns[] = $column->get_value();
            } elseif (is_array($column)) {
                foreach ($column as $c) {
                    if ($c instanceof \MUCRM\engine\eloquent\query\expression) {
                        $finalColumns[] = $c->get_value();
                    } else {
                        $finalColumns[] = $this->sanitize_identifier(trim((string) $c));
                    }
                }
            } elseif (is_string($column) && str_contains($column, ',')) {
                $parts = explode(',', $column);

                foreach ($parts as $p) {
                    $finalColumns[] = $this->sanitize_identifier(trim($p));
                }
            } else {
                $finalColumns[] = $this->sanitize_identifier(trim((string) $column));
            }
        }

        $this->columns = array_values(array_unique($finalColumns));

        return $this;
    }

    /**
     * Adds columns to the SELECT, written in SQL. It goes in as it is: never use user input in it.
     *
     * If no column was chosen yet, only these are returned (not *).
     * Put a ? in place of each value and the values in $bindings.
     *
     * Example:
     *   ->select_raw('SUM(price) as total, COUNT(*) as qty')
     *   ->select_raw('DATE(?) as ref', [$date])
     *
     * @param string $expression
     * @param array $bindings
     * @return self
     */
    public function select_raw(string $expression, array $bindings = []): self
    {
        if ($this->columns === ['*']) {
            $this->columns = [];
        }

        $this->columns[] = $expression;

        foreach ($bindings as $binding) {
            $this->selectBindings[] = $binding;
        }

        return $this;
    }

    /**
     * Finds a row by its primary key.
     *
     * @param mixed $value The ID value (int or string).
     * @return \MUCRM\engine\eloquent\model|\stdClass|null The row, or null when it does not exist.
     */
    public function find($value)
    {
        return $this->where($this->primaryKey, '=', $value)->first();
    }

    /**
     * Finds a row by its primary key, and throws an error when it does not exist.
     *
     * @param mixed $value The ID being looked up.
     * @return \MUCRM\engine\eloquent\model|\stdClass
     * @throws \MUCRM\engine\eloquent\model_not_found_exception When there is no row with this ID.
     */
    public function find_or_fail($value)
    {
        $result = $this->find($value);

        if (!$result) {
            throw new \MUCRM\engine\eloquent\model_not_found_exception("Registro não encontrado na tabela {$this->table}");
        }

        return $result;
    }

    /**
    * Inserts a row, or several when it receives a list of rows.
    *
    * @param array $attributes Column => value, or a list of rows in this format.
    * @return bool True on success.
    * @throws \Exception|\Throwable When the insert fails.
    */
    public function insert(array $attributes): bool
    {
        // Nothing to write (empty list of rows).
        if ($attributes === []) {
            $this->reset_builder();

            return true;
        }

        // List of rows: insert([[...], [...]]) writes them all at once (see handles_volume).
        if (array_is_list($attributes) && is_array($attributes[0])) {
            return $this->insert_many($attributes);
        }

        $this->insert_row($attributes, false);

        return true;
    }

    /**
     * Inserts one row and returns the key that the database generated (null when it
     * generated none). The key comes from this same INSERT, so it is never confused with one
     * generated in another table by a trigger or by a previous command.
     *
     * @internal Used by model::save(), create(), and first_or_create().
     */
    public function insert_get_id(array $attributes): int|string|null
    {
        return $this->insert_row($attributes, true);
    }

    /** The INSERT of insert() and insert_get_id(). */
    private function insert_row(array $attributes, bool $withId): mixed
    {
        $sanitizedColumns = [];

        foreach (array_keys($attributes) as $col) {
            $sanitizedColumns[] = $this->sanitize_identifier($col);
        }

        $columns = implode(', ', $sanitizedColumns);
        $table   = $this->sanitize_identifier($this->table);

        [$values, $bindings] = $this->write_values($attributes);

        $sql = "INSERT INTO {$table} ({$columns}) VALUES (" . implode(', ', $values) . ')';

        // insert_get_id(): the same command also returns the generated key.
        $sql  = $withId ? $this->grammar->compile_insert_get_id($sql) : $sql;
        $stmt = null;

        try {
            $stmt   = $this->db->prepare($sql);
            $result = $stmt->execute($bindings);

            if ($withId) {
                $result = $this->read_inserted_id($stmt);
            }

            $this->reset_builder();

            return $result;
        } catch (\Throwable $e) {
            // dblib: the result with the key is still open and would block the next command.
            if ($withId && $stmt) {
                $stmt->closeCursor();
            }

            \MUCRM\engine\support\log::error('builder@insert falhou', [
                'sql'     => $sql,
                'table'   => $this->table,
                'columns' => array_keys($attributes),
                'message' => $e->getMessage(),
            ]);

            $this->reset_builder();

            throw $e;
        }
    }

    /**
     * SQL of each value, and the values that go with the ? (a raw() goes straight into the SQL).
     *
     * @return array{0: list<string>, 1: list<mixed>}
     */
    private function write_values(array $attributes): array
    {
        $values   = [];
        $bindings = [];

        foreach ($attributes as $column => $value) {
            if ($value instanceof \MUCRM\engine\eloquent\query\expression) {
                $values[] = $value->get_value();

                continue;
            }

            $values[]   = '?';
            $bindings[] = $this->normalize_write_value($value, (string) $column);
        }

        return [$values, $bindings];
    }

    /** Reads the key that the INSERT has just generated. */
    private function read_inserted_id($stmt): int|string|null
    {
        if (!$this->grammar->insert_returns_id()) {
            $id = $this->db->lastInsertId();

            if ($id === false || $id === '' || $id === '0') {
                return null;
            }

            return (string) (int) $id === $id ? (int) $id : $id;
        }

        // SQL Server: the INSERT (or a trigger) may answer with row counts before the key: skip them.
        while ($stmt->columnCount() === 0) {
            try {
                if (!$stmt->nextRowset()) {
                    return null;
                }
            } catch (\PDOException $e) {
                // This driver returns only one result per command (SQLite, in the unit tests).
                if ($e->getCode() !== 'IM001') {
                    throw $e;
                }

                return $this->db->lastInsertId() ?: null;
            }
        }

        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        return is_array($row) ? ($row[$this->primaryKey] ?? $row['mucrm_id'] ?? null) : null;
    }

    /**
     * Counts the rows of the query.
     *
     * With a JOIN, counts each row of the main table once, even when the JOIN repeats
     * it. paginate() is different: it counts the rows that the query returns.
     *
     * It respects all the conditions of the query, including the ones in parentheses and subqueries.
     *
     * @return int
     * @throws \Exception|\Throwable When the SQL fails.
     */
    public function count(): int
    {
        return $this->run_count(true);
    }

    /**
     * How many rows the query returns, repeated ones included.
     */
    protected function count_rows(): int
    {
        return $this->run_count(false);
    }

    private function run_count(bool $distinctRows): int
    {
        // GROUP BY, HAVING, or DISTINCT: count the rows the query would return.
        if ($this->group !== '' || $this->havings !== [] || $this->distinct) {
            return (int) $this->aggregate_over_subquery('COUNT', '*');
        }

        $table = $this->sanitize_identifier($this->table);
        $joins = !empty($this->get_joins()) ? ' ' . implode(' ', $this->get_joins()) : '';
        $where = $this->grammar->compile_wheres($this);

        if ($joins !== '' && $distinctRows) {
            // A JOIN can repeat rows: count the different primary keys of the main table
            $pk  = $this->sanitize_identifier($this->table . '.' . $this->primaryKey);
            $sql = "SELECT COUNT(*) as total FROM (SELECT DISTINCT {$pk} AS mucrm_pk FROM {$table}{$joins}{$where}) AS mucrm_count_sub";
        } else {
            $sql = "SELECT COUNT(*) as total FROM {$table}{$joins}{$where}";
        }

        try {
            $stmt          = $this->db->prepare($sql);
            $finalBindings = array_merge($this->joinBindings, $this->get_where_bindings());
            $stmt->execute($finalBindings);

            $total = (int) $stmt->fetchColumn();
            $this->reset_builder();

            return $total;
        } catch (\Throwable $e) {
            \MUCRM\engine\support\log::error('builder@count falhou', [
                'sql'      => $sql,
                'bindings' => \MUCRM\engine\support\log::bindings(array_merge($this->joinBindings, $this->get_where_bindings())),
                'table'    => $this->table,
                'message'  => $e->getMessage(),
            ]);

            $this->reset_builder();

            throw $e;
        }
    }

    /**
     * Inserts a row and returns it.
     *
     * With a model class, it reads the new row back from the database after the INSERT.
     * model::create() is another method: it goes through save(),
     * with events and fillable.
     *
     * @param array $attributes Attributes of the new row.
     * @return \MUCRM\engine\eloquent\model|\stdClass|bool The new row as a model, or true when the query has no model class (DB::table()).
     */
    public function create(array $attributes)
    {
        $id = $attributes[$this->primaryKey] ?? null;

        // If the caller gave the key, use it; if not, use the one the database generated.
        if ($id || $attributes === [] || array_is_list($attributes)) {
            $success = $this->insert($attributes);
        } else {
            $id      = $this->insert_get_id($attributes);
            $success = true;
        }

        if ($success && $this->modelClass !== \stdClass::class) {
            if ($id) {
                return $this->find($id);
            }

            $modelClass = $this->modelClass;

            return new $modelClass($attributes, true);
        }

        return $success;
    }

    /**
     * Updates the rows that match the conditions, or one row by ID.
     *
     * @param array $attributes Column => new value.
     * @param mixed $id ID of the row to update. Without it, the WHERE conditions are used.
     * @return bool True on success.
     * @throws \Exception When there is no WHERE, so the whole table is not changed by mistake.
     * @throws \Throwable When the query fails.
     */
    public function update(array $attributes, $id = null): bool
    {
        if ($id !== null) {
            $this->forget_user_wheres();
            $this->where($this->primaryKey, $id);
        }

        $this->assert_plain_write('update');

        // A global scope is not enough: to change many rows, the query needs its own condition.
        if (!$this->has_user_wheres()) {
            throw new \Exception("Update sem WHERE!");
        }

        // Nothing to change.
        if ($attributes === []) {
            $this->reset_builder();

            return true;
        }

        [$values, $dataBindings] = $this->write_values($attributes);

        $sets = [];

        foreach (array_keys($attributes) as $position => $column) {
            $sets[] = $this->sanitize_identifier($column) . " = {$values[$position]}";
        }

        $table = $this->sanitize_identifier($this->table);
        $sql   = "UPDATE {$table} SET " . implode(', ', $sets) . $this->grammar->compile_wheres($this);

        try {
            $stmt    = $this->db->prepare($sql);
            $success = $stmt->execute(array_merge($dataBindings, $this->bindings));
            $this->reset_builder();

            return $success;
        } catch (\Throwable $e) {
            \MUCRM\engine\support\log::error('builder@update falhou', [
                'sql'      => $sql,
                'bindings' => \MUCRM\engine\support\log::bindings(array_merge($dataBindings, $this->bindings)),
                'table'    => $this->table,
                'message'  => $e->getMessage(),
            ]);

            $this->reset_builder();

            throw $e;
        }
    }

    /**
     * Adds $amount to a column: UPDATE col = col + $amount. The database does the calculation, so two
     * requests at the same moment both count.
     *
     * @param string           $column Column name.
     * @param int|float|string $amount Amount to add (default 1). Pass money as text ('10.50') to keep it exact.
     * @return bool
     * @throws \Exception When there is no WHERE.
     */
    public function increment(string $column, int|float|string $amount = 1): bool
    {
        return $this->adjust_column($column, $amount);
    }

    /**
     * Subtracts $amount from a column: UPDATE col = col - $amount. The database does the calculation,
     * so two requests at the same moment both count.
     *
     * @param string           $column Column name.
     * @param int|float|string $amount Amount to subtract (default 1). Pass money as text ('10.50') to keep it exact.
     * @return bool
     * @throws \Exception When there is no WHERE.
     */
    public function decrement(string $column, int|float|string $amount = 1): bool
    {
        return $this->adjust_column($column, $amount, '-');
    }

    /**
     * Does the work of increment() and decrement().
     *
     * @param string           $column
     * @param int|float|string $amount
     * @param string           $operator '+' or '-'.
     * @return bool
     * @throws \Exception
     */
    protected function adjust_column(string $column, int|float|string $amount, string $operator = '+'): bool
    {
        $this->assert_plain_write($operator === '+' ? 'increment' : 'decrement');
        if (!$this->has_user_wheres()) {
            throw new \Exception('increment/decrement sem WHERE!');
        }

        $table = $this->sanitize_identifier($this->table);
        $col   = $this->sanitize_identifier($column);
        // A decimal is written in the SQL as a number: sent as text, MySQL would add it as a float.
        [$value, $binds] = is_int($amount) ? ['?', [$amount]] : [$this->decimal_literal($amount), []];

        $sql   = "UPDATE {$table} SET {$col} = {$col} {$operator} {$value}" . $this->grammar->compile_wheres($this);
        $binds = array_merge($binds, $this->bindings);

        try {
            $stmt    = $this->db->prepare($sql);
            $success = $stmt->execute($binds);
            $this->reset_builder();

            return $success;
        } catch (\Throwable $e) {
            \MUCRM\engine\support\log::error('builder@adjustColumn falhou', [
                'sql'      => $sql,
                'bindings' => \MUCRM\engine\support\log::bindings($binds),
                'table'    => $this->table,
                'message'  => $e->getMessage(),
            ]);

            $this->reset_builder();

            throw $e;
        }
    }

    /**
     * The amount only with digits (10.5, -0.75), which is safe to write in the SQL.
     */
    private function decimal_literal(float|string $amount): string
    {
        $text = \MUCRM\engine\eloquent\model::decimal_string($amount);

        // A number written like 1.0E-7.
        if (is_numeric($text) && stripos($text, 'e') !== false) {
            $text = rtrim(rtrim(sprintf('%.12F', (float) $text), '0'), '.');
        }

        if (preg_match('/^-?\d+(\.\d+)?$/D', $text) !== 1) {
            throw new \InvalidArgumentException("increment/decrement: [{$amount}] não é um número.");
        }

        return str_starts_with($text, '-') ? "({$text})" : $text;
    }

    /**
     * Throws an error when an UPDATE or DELETE has LIMIT, OFFSET, or JOIN, which are not accepted
     * here. Ignoring them would change more rows than expected.
     */
    private function assert_plain_write(string $method): void
    {
        if ($this->limit !== null || $this->offset !== null || $this->joins !== []) {
            throw new \LogicException(
                "{$method}() não aceita limit(), offset() nem join(): busque os ids antes e use where_in('{$this->primaryKey}', \$ids)."
            );
        }
    }

    /**
     * Deletes the rows that match the conditions, or one row by ID.
     *
     * @param mixed $id ID of the row to delete. Without it, the WHERE conditions are used.
     * @return bool True on success.
     * @throws \Exception When there is no WHERE, so the whole table is not deleted by mistake.
     * @throws \Throwable When the query fails.
     */
    public function destroy($id = null): bool
    {
        if ($id !== null) {
            $this->forget_user_wheres();
            $this->where($this->primaryKey, $id);
        }

        $this->assert_plain_write('destroy');

        if (!$this->has_user_wheres()) {
            throw new \Exception("Delete sem WHERE!");
        }

        // With soft delete, only fills in deleted_at instead of removing the row (force_delete() removes it).
        if ($this->uses_soft_deletes() && !$this->forceDeleting) {
            return $this->update([$this->softDeleteColumn => date('Y-m-d\TH:i:s')]);
        }

        $table = $this->sanitize_identifier($this->table);
        $sql   = "DELETE FROM {$table}" . $this->grammar->compile_wheres($this);

        try {
            $stmt   = $this->db->prepare($sql);
            $result = $stmt->execute($this->bindings);
            $this->reset_builder();

            return $result;
        } catch (\Throwable $e) {
            \MUCRM\engine\support\log::error('builder@destroy falhou', [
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
     * The conditions in SQL, without the word WHERE.
     * @return string
     */
    public function compile_wheres_raw(): string
    {
        // Written without the word WHERE, instead of removing it later: subqueries (EXISTS) also have " WHERE ".
        return $this->grammar->compile_conditions($this);
    }

    /**
     * All the values, in the order of the ? in the SQL: SELECT (select_raw), JOIN (join_raw), WHERE, and HAVING.
     *
     * The values of groups in parentheses, EXISTS, and subqueries are copied to
     * $this->bindings when they are added (marked with 'merged'),
     * so they stay in the right order.
     *
     * @return array
     */
    public function get_final_bindings(): array
    {
        return array_merge($this->selectBindings, $this->joinBindings, $this->get_where_bindings(), $this->havingBindings);
    }

    /**
     * Only the values of the WHERE and EXISTS (not select_raw or JOIN), used by update().
     */
    public function get_where_bindings(): array
    {
        $all = $this->bindings;

        foreach ($this->wheres as $w) {
            // Without the 'merged' mark, the values were not copied yet: get them from the subquery.
            if (
                isset($w['query']) &&
                $w['query'] instanceof \MUCRM\engine\eloquent\builder &&
                $w['type'] !== 'nested' &&
                empty($w['merged'])
            ) {
                $all = array_merge($all, $w['query']->get_final_bindings());
            }
        }

        return $all;
    }

}
