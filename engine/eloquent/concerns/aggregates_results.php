<?php

namespace MUCRM\engine\eloquent\concerns;

use Closure;
use InvalidArgumentException;
use MUCRM\engine\eloquent\query\expression;

/**
 * Trait aggregates_results
 *
 * Relatórios direto no banco, sem carregar os registros na memória:
 *
 *   invoice::where_month('issued_at', 3)->sum('total');           // SELECT SUM(...)
 *   invoice::where('status', 'paid')->avg('total');
 *   customer::pluck('name', 'id');                                 // [id => nome]
 *   order::where('number', $n)->value('status');
 *   invoice::select('customer_id')->distinct()->count();
 *   invoice::select_raw('customer_id, SUM(total) AS spent')
 *       ->group_by('customer_id')
 *       ->having_raw('SUM(total) > ?', [10000])
 *       ->get();
 *   invoice::when($status, fn ($q, $status) => $q->where('status', $status))->get();
 *
 * Os agregados respeitam WHERE, JOIN e soft delete da query. Com GROUP BY,
 * HAVING ou DISTINCT eles calculam sobre as linhas que a query devolveria
 * (a query vira uma subquery).
 *
 * Utilizado exclusivamente por {@see \MUCRM\engine\eloquent\builder}.
 */
trait aggregates_results
{
    // ─── Consulta ───────────────────────────────────────────────────────────

    /**
     * SELECT DISTINCT: descarta as linhas repetidas.
     *
     *   invoice::select('customer_id')->distinct()->get();
     */
    public function distinct(bool $value = true): static
    {
        $this->distinct = $value;

        return $this;
    }

    /**
     * Condição HAVING (filtro depois do GROUP BY).
     *
     *   ->group_by('customer_id')->having(raw('SUM(total)'), '>', 1000)
     *   ->group_by('customer_id')->having('SUM(total)', '>', 1000)
     *
     * Para o mesmo código rodar nos três bancos, compare a expressão do agregado
     * (SUM(total)), não o apelido do select: só o MySQL aceita apelido no HAVING.
     *
     * @param string|expression $column   Coluna ou agregado (SUM(total), COUNT(id)).
     * @param mixed             $operator Operador, ou o valor quando chamado com dois argumentos.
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
     * HAVING unido por OR.
     */
    public function or_having($column, $operator = null, $value = null): static
    {
        if (func_num_args() === 2) {
            return $this->having($column, '=', $operator, 'OR');
        }

        return $this->having($column, $operator, $value, 'OR');
    }

    /**
     * HAVING em SQL bruto. Valores sempre como ? no SQL e no array $bindings.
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
     * HAVING bruto unido por OR.
     */
    public function or_having_raw(string $sql, array $bindings = []): static
    {
        return $this->having_raw($sql, $bindings, 'OR');
    }

    /**
     * Aplica $callback só quando $value é verdadeiro (filtro opcional de tela).
     *
     *   invoice::when($request->status, fn ($q, $status) => $q->where('status', $status))
     *       ->when($request->from, fn ($q, $from) => $q->where('issued_at', '>=', $from), fn ($q) => $q->where_month('issued_at', date('n')))
     *       ->get();
     *
     * O callback recebe a query e o valor. Se devolver algo, é isso que segue
     * na cadeia; se não devolver nada, segue a própria query.
     *
     * @param mixed         $value    Condição (uma Closure é chamada com a query).
     * @param callable      $callback Executado quando $value é verdadeiro.
     * @param callable|null $default  Executado quando $value é falso.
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
     * O contrário de when(): aplica $callback quando $value é falso.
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

    // ─── Agregados ──────────────────────────────────────────────────────────

    /**
     * SUM(coluna). Sem linhas devolve 0.
     *
     * Coluna inteira devolve int. DECIMAL devolve o texto exato do banco
     * ('1530.75'), sem passar por float, para não perder centavo.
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
     * AVG(coluna) como float. Sem linhas devolve null.
     *
     * @param string|expression $column
     */
    public function avg($column): ?float
    {
        $value = $this->aggregate('AVG', $column);

        return $value === null ? null : (float) $value;
    }

    /**
     * Atalho para avg().
     */
    public function average($column): ?float
    {
        return $this->avg($column);
    }

    /**
     * MIN(coluna), como o banco devolve (número, texto ou data). Sem linhas: null.
     *
     * @param string|expression $column
     */
    public function min($column): mixed
    {
        return $this->aggregate('MIN', $column);
    }

    /**
     * MAX(coluna), como o banco devolve (número, texto ou data). Sem linhas: null.
     *
     * @param string|expression $column
     */
    public function max($column): mixed
    {
        return $this->aggregate('MAX', $column);
    }

    /**
     * Valores de uma coluna, sem montar models. Com $key, o array vem indexado
     * por essa coluna:
     *
     *   customer::order_by('name')->pluck('name');        // ['Acme', 'Beta']
     *   customer::pluck('name', 'id');                     // [1 => 'Acme', 2 => 'Beta']
     *
     * Os valores vêm crus do banco (sem os casts do model).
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
     * Valor de uma coluna da primeira linha (ou null). Respeita o ORDER BY.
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
     * Executa um agregado (SUM, AVG, MIN, MAX, COUNT) e devolve o valor cru.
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

        // Só o agregado no SELECT: o ORDER BY e os bindings do select_raw saem.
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
     * Agregado sobre as linhas que a query devolveria (GROUP BY, HAVING, DISTINCT):
     *
     *   SELECT AVG([spent]) FROM (SELECT customer_id, SUM(total) AS spent ... GROUP BY ...) AS mucrm_aggregate
     *
     * A coluna é procurada pelo nome dentro da subquery: use o apelido do
     * select (spent) ou o nome da coluna sem a tabela.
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

    // ─── Apoio ──────────────────────────────────────────────────────────────

    /**
     * Cópia da query sem eager loading, contagens e lock: base dos agregados,
     * pluck() e value().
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
     * Compila o SELECT de $q, executa e devolve todas as linhas no modo pedido.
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
     * Liga os valores ao comando com o tipo certo (int, bool, null, texto),
     * igual ao get().
     */
    protected function bind_values(\PDOStatement $stmt, array $values): void
    {
        foreach (array_values($values) as $index => $value) {
            $position = $index + 1;

            if (is_int($value)) {
                $stmt->bindValue($position, $value, \PDO::PARAM_INT);
            } elseif (is_bool($value)) {
                $stmt->bindValue($position, $value ? 1 : 0, \PDO::PARAM_INT);
            } elseif ($value === null) {
                $stmt->bindValue($position, null, \PDO::PARAM_NULL);
            } else {
                $stmt->bindValue($position, (string) $value, \PDO::PARAM_STR);
            }
        }
    }

    /**
     * Coluna de um agregado: raw() entra literal, '*' só vale para COUNT, texto é escapado.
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
     * Coluna de pluck()/value(): raw() entra literal, texto é escapado.
     */
    protected function select_column($column): string
    {
        if ($column instanceof expression) {
            return $column->get_value();
        }

        return $this->plain_column($column, 'pluck/value');
    }

    /**
     * Coluna simples (com ou sem tabela), sem apelido.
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
     * Coluna do HAVING: raw() entra literal; texto é escapado e aceita agregado
     * (SUM(total) vira SUM([total])).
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
     * Número do banco para PHP: inteiro vira int, decimal fica no texto exato.
     * O SQL Server sem formatação devolve '.30'; aqui vira '0.30'.
     */
    protected function normalize_number(mixed $value): int|float|string
    {
        if (is_int($value) || is_float($value)) {
            return $value;
        }

        $value = trim((string) $value);

        if (preg_match('/^-?\d+$/', $value)) {
            $int = (int) $value;

            // Inteiro maior que PHP_INT_MAX continua texto para não virar float.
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
