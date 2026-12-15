<?php

namespace MUCRM\engine\eloquent\concerns;

/**
 * Trait query_executor
 *
 * Direct read and write commands for the query builder:
 * INSERT, UPDATE, DELETE, COUNT, SELECT by primary key (find), and bulk insert.
 *
 * Every call runs through PDO and returns typed results or throws a traceable exception.
 *
 * Used only by {@see \MUCRM\engine\eloquent\builder}.
 *
 * Inherited from builder:
 * @property mixed        $db          PDO instance of the active connection.
 * @property string       $table       Main table of the query.
 * @property string       $primaryKey  Primary key column name.
 * @property array        $wheres      Registered WHERE conditions.
 * @property array        $bindings    Bound parameters (\? placeholders).
 * @property array        $joinBindings Bindings of the JOINs (join_raw / left_join_raw).
 * @property string       $modelClass  FQCN of the model class used for hydration.
 * @property array        $columns     Columns selected in the SELECT.
 * @property array        $with        Relations for eager loading.
 * @property array        $withCounts  Relations to count via with_count().
 * @property \MUCRM\engine\eloquent\query\grammar $grammar Active SQL grammar.
 * @property ?string      $softDeleteColumn Soft-delete column (null = no soft delete).
 * @property bool         $forceDeleting    true during force_delete().
 *
 * Inherited from builder / builds_queries:
 * @method bool uses_soft_deletes()                              Whether the query uses soft delete.
 * @method \MUCRM\engine\eloquent\builder where(mixed $col, mixed $op, mixed $val)  Adds a WHERE.
 * @method \MUCRM\engine\eloquent\builder clone_query()         Clones the builder, keeping its state.
 * @method array get_final_bindings()                            Returns every binding.
 * @method \MUCRM\engine\eloquent\builder select(mixed ...$c) Sets the SELECT columns.
 * @method \MUCRM\engine\eloquent\builder limit(int $value)    Sets the row limit.
 *
 * Inherited from sanitize_identifier:
 * @method string sanitize_identifier(string $value)           Escapes an identifier (column/table).
 */
trait query_executor
{
    /**
     * Sets the primary key for the builder.
     * @param string $key
     * @return \MUCRM\engine\eloquent\builder
     */
    public function set_primary_key(string $key): \MUCRM\engine\eloquent\builder
    {
        $this->primaryKey = $key;

        return $this;
    }

    /**
    * Sets the columns for the SELECT.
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
     * Sets SELECT columns from a raw SQL expression.
     *
     * Replaces the current SELECT while it is still ["*"]; otherwise it appends.
     * Bindings (?) in the expression run before the WHERE bindings.
     *
     * Exemplo:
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
     * Looks up a single row by the primary key value.
     *
     * @param mixed $value The ID value (int or string).
     * @return \MUCRM\engine\eloquent\model|\stdClass|null The row that was found, or null.
     */
    public function find($value)
    {
        return $this->where($this->primaryKey, '=', $value)->first();
    }

    /**
     * Looks up a row by ID, or fails loudly (throws).
     *
     * @param mixed $value The ID being looked up.
     * @return \MUCRM\engine\eloquent\model|\stdClass The instance found in the database.
     * @throws \Exception When the ID is not in the table.
     */
    public function find_or_fail($value)
    {
        $result = $this->find($value);

        if (!$result) {
            throw new \Exception("Registro não encontrado na tabela {$this->table}");
        }

        return $result;
    }

    /**
    * Inserts a new row into the database.
    *
    * @param array $attributes Associative array of column => value pairs to insert.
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

        // List of rows: insert([[...], [...]]) writes in bulk (see handles_volume).
        if (array_is_list($attributes) && is_array($attributes[0])) {
            return $this->insert_many($attributes);
        }

        $sanitizedColumns = [];

        foreach (array_keys($attributes) as $col) {
            $sanitizedColumns[] = $this->sanitize_identifier($col);
        }

        $columns      = implode(', ', $sanitizedColumns);
        $placeholders = implode(', ', array_fill(0, count($attributes), '?'));
        $table        = $this->sanitize_identifier($this->table);
        $sql          = "INSERT INTO {$table} ({$columns}) VALUES ({$placeholders})";

        try {
            $stmt   = $this->db->prepare($sql);
            $result = $stmt->execute(array_values($attributes));
            $this->reset_builder();

            return $result;
        } catch (\Throwable $e) {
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
     * Returns the scalar COUNT of the query's rows.
     *
     * Groups local and nested bindings so the count matches what the query would return.
     *
     * @return int How many rows match the `where`.
     * @throws \Exception|\Throwable When the SQL fails.
     */
    public function count(): int
    {
        // GROUP BY, HAVING, or DISTINCT: count the rows the query would return.
        if ($this->group !== '' || $this->havings !== [] || $this->distinct) {
            return (int) $this->aggregate_over_subquery('COUNT', '*');
        }

        $table = $this->sanitize_identifier($this->table);
        $joins = !empty($this->get_joins()) ? ' ' . implode(' ', $this->get_joins()) : '';
        $where = $this->grammar->compile_wheres($this);

        if ($joins !== '') {
            // JOINs can duplicate rows — count distinct on the base table's primary key
            $pk  = $this->sanitize_identifier($this->table . '.' . $this->primaryKey);
            $sql = "SELECT COUNT(*) as total FROM (SELECT DISTINCT {$pk} AS mucrm_pk FROM {$table}{$joins}{$where}) AS mucrm_count_sub";
        } else {
            $sql = "SELECT COUNT(*) as total FROM {$table}{$where}";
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
                'bindings' => array_merge($this->joinBindings, $this->get_where_bindings()),
                'table'    => $this->table,
                'message'  => $e->getMessage(),
            ]);

            $this->reset_builder();

            throw $e;
        }
    }

    /**
     * Shortcut that inserts and returns the instantiated model.
     *
     * Wraps `insert` followed by a lookup that returns the
     * newly created instance. This is the usual way to persist a new row
     * with Active Record.
     *
     * @param array $attributes Attributes of the new row.
     * @return \MUCRM\engine\eloquent\model|\stdClass|bool The hydrated instance of the new row, or a boolean when it fails.
     */
    public function create(array $attributes)
    {
        $success = $this->insert($attributes);

        if ($success && $this->modelClass !== \stdClass::class) {

            $id = $attributes[$this->primaryKey] ?? null;

            if (!$id) {
                $id = $this->db->lastInsertId();
            }

            if ($id) {
                return $this->find($id);
            }

            $modelClass = $this->modelClass;

            return new $modelClass($attributes, true);
        }

        return $success;
    }

    /**
     * Updates rows in the database.
     *
     * @param array $attributes Associative array of column => value pairs to update.
     * @param mixed $id Optional ID for a direct update. When omitted, the current wheres apply.
     * @return bool True on success.
     * @throws \Exception When update is called with no WHERE, as a safety check.
     * @throws \Throwable When the query fails.
     */
    public function update(array $attributes, $id = null): bool
    {
        $sets         = [];
        $dataBindings = [];

        foreach ($attributes as $column => $value) {
            $sets[]         = $this->sanitize_identifier($column) . " = ?";
            $dataBindings[] = $value;
        }

        if ($id !== null) {
            $this->reset_wheres();
            $this->where($this->primaryKey, $id);
        }

        // A global scope alone does not count: a bulk update needs a condition.
        if (!$this->has_user_wheres()) {
            throw new \Exception("Update sem WHERE!");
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
                'bindings' => array_merge($dataBindings, $this->bindings),
                'table'    => $this->table,
                'message'  => $e->getMessage(),
            ]);

            $this->reset_builder();

            throw $e;
        }
    }

    /**
     * Atomically increments a column via UPDATE col = col + $amount.
     *
     * @param string $column  Column name.
     * @param int    $amount  Amount to add (default 1).
     * @return bool
     * @throws \Exception When called with no WHERE.
     */
    public function increment(string $column, int $amount = 1): bool
    {
        return $this->adjust_column($column, $amount);
    }

    /**
     * Atomically decrements a column via UPDATE col = col - $amount.
     *
     * @param string $column  Column name.
     * @param int    $amount  Amount to subtract (default 1).
     * @return bool
     * @throws \Exception When called with no WHERE.
     */
    public function decrement(string $column, int $amount = 1): bool
    {
        return $this->adjust_column($column, -$amount);
    }

    /**
     * Applies an atomic increment or decrement on the given column.
     *
     * @param string $column
     * @param int    $amount Positive increments; negative decrements.
     * @return bool
     * @throws \Exception
     */
    protected function adjust_column(string $column, int $amount): bool
    {
        if (!$this->has_user_wheres()) {
            throw new \Exception('increment/decrement sem WHERE!');
        }

        $table = $this->sanitize_identifier($this->table);
        $col   = $this->sanitize_identifier($column);
        $sql   = "UPDATE {$table} SET {$col} = {$col} + ?" . $this->grammar->compile_wheres($this);
        $binds = array_merge([$amount], $this->bindings);

        try {
            $stmt    = $this->db->prepare($sql);
            $success = $stmt->execute($binds);
            $this->reset_builder();

            return $success;
        } catch (\Throwable $e) {
            \MUCRM\engine\support\log::error('builder@adjustColumn falhou', [
                'sql'      => $sql,
                'bindings' => $binds,
                'table'    => $this->table,
                'message'  => $e->getMessage(),
            ]);

            $this->reset_builder();

            throw $e;
        }
    }

    /**
     * Deletes rows from the database.
     *
     * @param mixed $id Optional ID for a direct delete. When omitted, the current wheres apply.
     * @return bool True on success.
     * @throws \Exception When delete is called with no WHERE, so the table is not truncated by accident.
     * @throws \Throwable When the query fails.
     */
    public function destroy($id = null): bool
    {
        if ($id !== null) {
            $this->reset_wheres();
            $this->where($this->primaryKey, $id);
        }

        if (!$this->has_user_wheres()) {
            throw new \Exception("Delete sem WHERE!");
        }

        // Soft-delete table: sets deleted_at instead of removing the row (force_delete() removes it).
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
                'bindings' => $this->bindings,
                'table'    => $this->table,
                'message'  => $e->getMessage(),
            ]);

            $this->reset_builder();

            throw $e;
        }
    }

    /**
     * Compiles the WHERE conditions without the WHERE prefix.
     * @return string
     */
    public function compile_wheres_raw(): string
    {
        // Drops only the prefix: subqueries (EXISTS) also contain " WHERE ".
        return $this->grammar->compile_conditions($this);
    }

    /**
     * Bindings in SQL order: SELECT (select_raw), JOIN (join_raw), WHERE, and HAVING.
     *
     * Nested groups, EXISTS, and subqueries copy their bindings onto
     * $this->bindings when they are added (the 'merged' flag),
     * which keeps the placeholders in place.
     *
     * @return array
     */
    public function get_final_bindings(): array
    {
        return array_merge($this->selectBindings, $this->joinBindings, $this->get_where_bindings(), $this->havingBindings);
    }

    /**
     * WHERE/EXISTS bindings only (no select_raw, no JOIN) — used by count()/update.
     */
    public function get_where_bindings(): array
    {
        $all = $this->bindings;

        foreach ($this->wheres as $w) {
            // Compatibility: old entries without the 'merged' flag (bindings not copied).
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
