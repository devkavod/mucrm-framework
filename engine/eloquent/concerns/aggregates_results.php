<?php

namespace MUCRM\engine\eloquent\concerns;

use Closure;
use InvalidArgumentException;
use MUCRM\engine\database\{pretend_statement, traced_statement};
use MUCRM\engine\eloquent\query\expression;

/**
 * Trait aggregates_results
 *
 * Totals calculated by the database, without loading the rows into memory:
 *
 *   invoice::where_month('issued_at', 3)->sum('total');           // SELECT SUM(...)
 *   invoice::where('status', 'paid')->avg('total');
 *   customer::pluck('name', 'id');                                 // [id => name]
 *   order::where('number', $n)->value('status');
 *   invoice::select('customer_id')->distinct()->count();
 *   invoice::select_raw('customer_id, SUM(total) AS spent')
 *       ->group_by('customer_id')
 *       ->having_raw('SUM(total) > ?', [10000])
 *       ->get();
 *   invoice::when($status, fn ($q, $status) => $q->where('status', $status))->get();
 *
 * The totals respect the query's WHERE, JOIN, and soft delete. With GROUP BY,
 * HAVING, or DISTINCT, the total is made from the rows that the query would return
 * (the query becomes a subquery).
 *
 * Used only by {@see \MUCRM\engine\eloquent\builder}.
 */
trait aggregates_results
{
    // Query

    /**
     * SELECT DISTINCT: removes repeated rows.
     *
     *   invoice::select('customer_id')->distinct()->get();
     */
    public function distinct(bool $value = true): static
    {
        $this->distinct = $value;

        return $this;
    }

    /**
     * HAVING condition (filter after GROUP BY).
     *
     *   ->group_by('customer_id')->having(raw('SUM(total)'), '>', 1000)
     *   ->group_by('customer_id')->having('SUM(total)', '>', 1000)
     *
     * To make the same code work on all the databases, compare the calculation
     * (SUM(total)), not the name given to it in the select: only MySQL accepts that name in HAVING.
     *
     * @param string|expression $column   Column or aggregate (SUM(total), COUNT(id)).
     * @param mixed             $operator Operator, or the value when called with two arguments.
     */
    public function having($column, $operator = null, $value = null, string $boolean = 'AND'): static
    {
        if (func_num_args() === 2) {
            [$value, $operator] = [$operator, '='];
        }

        $operator = $this->sanitize_operator($operator ?? '=');

        if ($operator === 'IN' || $operator === 'NOT IN') {
            throw new InvalidArgumentException('Use having_raw() para IN/NOT IN no HAVING.');
        }

        $this->havings[] = [
            'sql'     => $this->having_column($column) . " {$operator} ?",
            'boolean' => $this->sanitize_boolean($boolean),
        ];

        $this->havingBindings[] = $this->normalize_where_value($value);

        return $this;
    }

    /**
     * HAVING joined with OR.
     */
    public function or_having($column, $operator = null, $value = null): static
    {
        if (func_num_args() === 2) {
            return $this->having($column, '=', $operator, 'OR');
        }

        return $this->having($column, $operator, $value, 'OR');
    }

    /**
     * HAVING written in SQL. Put a ? in place of each value and the values in $bindings.
     *
     *   ->having_raw('SUM(total) BETWEEN ? AND ?', [1000, 5000])
     */
    public function having_raw(string $sql, array $bindings = [], string $boolean = 'AND'): static
    {
        if (trim($sql) === '') {
            throw new InvalidArgumentException('A condição do HAVING não pode ser vazia.');
        }

        $this->havings[] = ['sql' => $sql, 'boolean' => $this->sanitize_boolean($boolean)];

        foreach ($bindings as $binding) {
            $this->havingBindings[] = $this->normalize_where_value($binding);
        }

        return $this;
    }

    /**
     * HAVING written in SQL, joined with OR.
     */
    public function or_having_raw(string $sql, array $bindings = []): static
    {
        return $this->having_raw($sql, $bindings, 'OR');
    }

    /**
     * Runs $callback only when $value is filled in (for a filter that the user may leave empty).
     *
     *   invoice::when($request->status, fn ($q, $status) => $q->where('status', $status))
     *       ->when($request->from, fn ($q, $from) => $q->where('issued_at', '>=', $from), fn ($q) => $q->where_month('issued_at', date('n')))
     *       ->get();
     *
     * The callback receives the query and the value. If it returns something, the next
     * methods are called on that; if it returns nothing, they are called on the query.
     *
     * @param mixed         $value    Condition (a function is called with the query to get it).
     * @param callable      $callback Runs when $value counts as true.
     * @param callable|null $default  Runs when $value counts as false (null, '', 0, []...).
     */
    public function when($value, callable $callback, ?callable $default = null): mixed
    {
        $value = $value instanceof Closure ? $value($this) : $value;

        if ($value) {
            return $callback($this, $value) ?? $this;
        }

        if ($default !== null) {
            return $default($this, $value) ?? $this;
        }

        return $this;
    }

    /**
     * The opposite of when(): runs $callback when $value counts as false.
     */
    public function unless($value, callable $callback, ?callable $default = null): mixed
    {
        $value = $value instanceof Closure ? $value($this) : $value;

        if (!$value) {
            return $callback($this, $value) ?? $this;
        }

        if ($default !== null) {
            return $default($this, $value) ?? $this;
        }

        return $this;
    }

    // Aggregates

    /**
     * Sum of a column. Returns 0 when there are no rows.
     *
     * An integer column returns int. DECIMAL returns the exact text from the database
     * ('1530.75') and not a float, so no cent is lost.
     *
     *   invoice::where_month('issued_at', 3)->where_year('issued_at', 2026)->sum('total');
     *   order_item::where('order_id', 7)->sum(raw('quantity * unit_price'));
     *
     * @param string|expression $column
     */
    public function sum($column): int|float|string
    {
        $value = $this->aggregate('SUM', $column);

        return $value === null ? 0 : $this->normalize_number($value);
    }

    /**
     * Average of a column, as float. Returns null when there are no rows.
     *
     * @param string|expression $column
     */
    public function avg($column): ?float
    {
        $value = $this->aggregate('AVG', $column);

        return $value === null ? null : (float) $value;
    }

    /**
     * The same as avg().
     */
    public function average($column): ?float
    {
        return $this->avg($column);
    }

    /**
     * Smallest value of the column, as the database returns it (number, text, or date). No rows: null.
     *
     * @param string|expression $column
     */
    public function min($column): mixed
    {
        return $this->aggregate('MIN', $column);
    }

    /**
     * Largest value of the column, as the database returns it (number, text, or date). No rows: null.
     *
     * @param string|expression $column
     */
    public function max($column): mixed
    {
        return $this->aggregate('MAX', $column);
    }

    /**
     * Values of one column, without creating models. With $key, that column gives the
     * keys of the array:
     *
     *   customer::order_by('name')->pluck('name');        // ['Acme', 'Beta']
     *   customer::pluck('name', 'id');                     // [1 => 'Acme', 2 => 'Beta']
     *
     * Values come as the database returns them (without the model's casts).
     *
     * @param string|expression      $column
     * @param string|expression|null $key
     * @return array<int|string, mixed>
     */
    public function pluck($column, $key = null): array
    {
        $q = $this->prepare_column_query();

        $q->columns = [$this->select_column($column)];

        if ($key !== null) {
            $q->columns[] = $this->select_column($key);
        }

        $rows = $q->run_select($q, \PDO::FETCH_NUM, 'pluck');

        $this->reset_builder();

        $values = [];

        foreach ($rows as $row) {
            if ($key === null) {
                $values[] = $row[0];
            } else {
                $values[$row[1]] = $row[0];
            }
        }

        return $values;
    }

    /**
     * The value of one column in the first row (or null). Follows the ORDER BY.
     *
     *   $status = order::where('number', 'PED-1001')->value('status');
     *
     * @param string|expression $column
     */
    public function value($column): mixed
    {
        $q = $this->prepare_column_query();

        $q->columns = [$this->select_column($column)];
        $q->limit   = 1;
        $q->offset  = null;

        $rows = $q->run_select($q, \PDO::FETCH_NUM, 'value');

        $this->reset_builder();

        return $rows[0][0] ?? null;
    }

    /**
     * Runs SUM, AVG, MIN, MAX or COUNT and returns the value as it came from the database.
     *
     * @param string|expression $column
     */
    public function aggregate(string $function, $column): mixed
    {
        $function = strtoupper($function);

        if (!in_array($function, ['SUM', 'AVG', 'MIN', 'MAX', 'COUNT'], true)) {
            throw new InvalidArgumentException("Agregado não suportado: {$function}");
        }

        if ($this->group !== '' || $this->havings !== [] || $this->distinct) {
            return $this->aggregate_over_subquery($function, $column);
        }

        $q = $this->prepare_column_query();

        // Only the total goes in the SELECT: the ORDER BY and the values of select_raw() are removed.
        $q->columns        = [$this->grammar->compile_aggregate($function, $this->aggregate_column($column)) . ' AS ' . $this->grammar->wrap('aggregate')];
        $q->selectBindings = [];
        $q->order          = '';
        $q->limit          = null;
        $q->offset         = null;

        $rows = $q->run_select($q, \PDO::FETCH_NUM, strtolower($function));

        $this->reset_builder();

        return $rows[0][0] ?? null;
    }

    /**
     * The total of the rows that the query would return (GROUP BY, HAVING, DISTINCT):
     *
     *   SELECT AVG([spent]) FROM (SELECT customer_id, SUM(total) AS spent ... GROUP BY ...) AS mucrm_aggregate
     *
     * The column is searched by its name in the subquery: use the name given in the
     * select (spent) or the column name without the table.
     *
     * @param string|expression $column
     */
    protected function aggregate_over_subquery(string $function, $column): mixed
    {
        $q = $this->prepare_column_query();

        $q->order  = '';
        $q->limit  = null;
        $q->offset = null;

        if ($column instanceof expression) {
            $outer = $column->get_value();
        } elseif ($column === '*') {
            $outer = '*';
        } else {
            $parts = explode('.', str_replace(['[', ']', '`', '"'], '', trim((string) $column)));
            $outer = $this->grammar->wrap((string) preg_replace('/[^a-zA-Z0-9_]/', '', end($parts)));
        }

        $expression = $function === 'COUNT' && $outer === '*'
            ? 'COUNT(*)'
            : $this->grammar->compile_aggregate($function, $outer);

        $sql = "SELECT {$expression} AS " . $this->grammar->wrap('aggregate')
            . ' FROM (' . $q->grammar->compile_select($q) . ') AS ' . $this->grammar->wrap('mucrm_aggregate');

        try {
            $stmt = $this->db->prepare($sql);
            $this->bind_values($stmt, $q->get_final_bindings());
            $stmt->execute();

            $value = $stmt->fetchColumn();
            $this->reset_builder();

            return $value === false ? null : $value;
        } catch (\Throwable $e) {
            \MUCRM\engine\support\log::error('builder@' . strtolower($function) . ' falhou', [
                'sql'     => $sql,
                'table'   => $this->table,
                'message' => $e->getMessage(),
            ]);

            $this->reset_builder();

            throw $e;
        }
    }

    // Helpers

    /**
     * A copy of the query without relations, counts, or lock. The totals, pluck()
     * and value() start from it.
     */
    protected function prepare_column_query(): static
    {
        $q             = $this->clone_query();
        $q->with       = [];
        $q->withCounts = [];
        $q->useLock    = false;

        return $q;
    }

    /**
     * Runs the SELECT of $q and returns all the rows in the requested PDO format.
     */
    protected function run_select(self $q, int $mode, string $method): array
    {
        $sql = $q->grammar->compile_select($q);

        try {
            $stmt = $q->db->prepare($sql);
            $this->bind_values($stmt, $q->get_final_bindings());
            $stmt->execute();

            return $stmt->fetchAll($mode);
        } catch (\Throwable $e) {
            \MUCRM\engine\support\log::error("builder@{$method} falhou", [
                'sql'     => $sql,
                'table'   => $this->table,
                'message' => $e->getMessage(),
            ]);

            $this->reset_builder();

            throw $e;
        }
    }

    /**
     * Gives the values to the statement with the right type (int, bool, null, text),
     * as get() does.
     */
    protected function bind_values(\PDOStatement|traced_statement|pretend_statement $stmt, array $values): void
    {
        foreach (array_values($values) as $index => $value) {
            $position = $index + 1;

            if (is_int($value)) {
                $stmt->bindValue($position, $value, \PDO::PARAM_INT);
            } elseif (is_bool($value)) {
                $value = $this->grammar->boolean_value($value);
                $stmt->bindValue($position, $value, is_int($value) ? \PDO::PARAM_INT : \PDO::PARAM_STR);
            } elseif ($value === null) {
                $stmt->bindValue($position, null, \PDO::PARAM_NULL);
            } else {
                $stmt->bindValue($position, (string) $value, \PDO::PARAM_STR);
            }
        }
    }

    /**
     * Column of a total: raw() goes in as it is, '*' is only accepted in COUNT, text is quoted safely.
     */
    protected function aggregate_column($column): string
    {
        if ($column instanceof expression) {
            return $column->get_value();
        }

        if ($column === '*') {
            return '*';
        }

        return $this->plain_column($column, 'agregado');
    }

    /**
     * Column of pluck() and value(): raw() goes in as it is, text is quoted safely.
     */
    protected function select_column($column): string
    {
        if ($column instanceof expression) {
            return $column->get_value();
        }

        return $this->plain_column($column, 'pluck/value');
    }

    /**
     * Accepts only a column name (with or without the table), without a new name (AS).
     */
    protected function plain_column($column, string $where): string
    {
        if (!is_string($column) || trim($column) === '' || trim($column) === '*') {
            throw new InvalidArgumentException("Coluna inválida em {$where}.");
        }

        if (preg_match('/\s+as\s+/i', $column)) {
            throw new InvalidArgumentException("Alias não é permitido em {$where}: {$column}");
        }

        return $this->sanitize_identifier(trim($column));
    }

    /**
     * Column of the HAVING: raw() goes in as it is; text is quoted safely and may have a
     * function (SUM(total) becomes SUM([total])).
     */
    protected function having_column($column): string
    {
        if ($column instanceof expression) {
            return $column->get_value();
        }

        if (!is_string($column) || trim($column) === '') {
            throw new InvalidArgumentException('Coluna inválida no HAVING.');
        }

        return $this->sanitize_identifier(trim($column));
    }

    /**
     * Converts a number from the database: an integer becomes int, a decimal stays as exact text.
     * SQL Server may return '.30'; here it becomes '0.30'.
     */
    protected function normalize_number(mixed $value): int|float|string
    {
        if (is_int($value) || is_float($value)) {
            return $value;
        }

        $value = trim((string) $value);

        if (preg_match('/^-?\d+$/', $value)) {
            $int = (int) $value;

            // An integer too large for PHP stays as text, because as a float it would lose digits.
            return (string) $int === ltrim($value, '+') ? $int : $value;
        }

        if (str_starts_with($value, '.')) {
            return '0' . $value;
        }

        if (str_starts_with($value, '-.')) {
            return '-0' . substr($value, 1);
        }

        return $value;
    }
}
