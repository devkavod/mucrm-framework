<?php

namespace MUCRM\engine\eloquent\query;

use MUCRM\engine\eloquent\builder;

/**
 * Classe abstrata grammar
 *
 * Define o contrato e a lógica compartilhada de compilação de queries SQL
 * para todos os bancos de dados suportados pelo Engine.
 *
 * Cada banco de dados concreto (SQL Server, MySQL) deve estender esta classe
 * e implementar os métodos abstratos que definem a sintaxe específica.
 *
 * ── Métodos implementados (compartilhados entre todos os bancos) ─────────────
 * - compile_select(): Orquestra a compilação do SELECT completo.
 * - compile_base_select(): Monta SELECT + FROM + JOINs + WHERE + GROUP + ORDER.
 * - compile_wheres() / compile_conditions() / compile_where(): cláusula WHERE
 *   (basic, null, in, between, column, date, date_part, like, raw, nested, EXISTS, sub).
 * - compile_date_part() / compile_like(): pontos sobrescritos por driver.
 * - compile_order_raw(): Extrai a expressão ORDER BY pura para uso no ROW_NUMBER().
 *
 * ── Métodos abstratos (implementados por cada gramática) ─────────────────────
 * - wrap(): Escapa identificadores com o delimitador correto para cada banco.
 * - compile_columns(): Monta a lista de colunas do SELECT (com TOP N no SQL Server).
 * - compile_limit_offset(): Gera LIMIT/OFFSET para MySQL ou vazio para SQL Server.
 * - compile_lock(): Gera a cláusula de lock pessímista (FOR UPDATE / WITH (UPDLOCK)).
 * - compile_queue_next_job(): SQL nativo para buscar o próximo job da fila.
 */
abstract class grammar
{
    /**
     * Monta a query SELECT completa, delegando o comportamento de limit/offset
     * para o método `compile_limit_offset` de cada gramática.
     */
    public function compile_select(builder $query): string
    {
        return $this->compile_base_select($query) . $this->compile_limit_offset($query);
    }

    /**
     * Monta a parte base do SELECT (colunas, FROM, JOINs, WHERE, GROUP BY, ORDER BY)
     * sem incluir limit/offset. Pode ser reutilizado por subclasses que precisam
     * envolver essa query em uma subquery (ex.: ROW_NUMBER no SQL Server 2008).
     */
    protected function compile_base_select(builder $query): string
    {
        $sql = $this->compile_columns($query);
        $sql .= " FROM " . $this->wrap($query->get_table());

        if (!empty($query->get_joins())) {
            $sql .= " " . implode(" ", $query->get_joins());
        }

        $sql .= $this->compile_wheres($query);

        if ($query->get_group()) {
            $sql .= $query->get_group();
        }

        if ($query->get_order()) {
            $sql .= $query->get_order();
        }

        return $sql;
    }

    /**
     * Retorna apenas a expressão ORDER BY sem espaço inicial (ex.: "ORDER BY [id] ASC").
     * Usado pelo sql_server_grammar para compor o ROW_NUMBER() OVER (ORDER BY ...).
     * Se não houver ORDER BY definido, retorna um fallback por (SELECT NULL) para
     * compatibilidade com SQL Server 2008 (ROW_NUMBER exige ORDER BY obrigatório).
     */
    public function compile_order_raw(builder $query): string
    {
        $order = trim($query->get_order());

        if ($order !== '') {
            // Remove o prefixo " ORDER BY " e retorna só a expressão
            return preg_replace('/^\s*ORDER\s+BY\s+/i', '', $order);
        }

        // Fallback: ROW_NUMBER() exige ORDER BY — usa (SELECT NULL) como ordem neutra
        return '(SELECT NULL)';
    }

    /**
     * Envolve um identificador com o delimitador do banco ('*' não é envolvido).
     */
    abstract public function wrap(string $value): string;

    /**
     * SELECT do próximo job disponível da tabela queue_jobs, com lock para que dois
     * workers não peguem o mesmo job. Usa os parâmetros nomeados :expired e :now.
     *
     * @param bool $filterByQueue Restringe a uma fila (parâmetro nomeado :queue).
     */
    abstract public function compile_queue_next_job(bool $filterByQueue = false): string;

    abstract protected function compile_columns(builder $query): string;

    abstract protected function compile_limit_offset(builder $query): string;

    /**
     * Compila a cláusula de lock pessímista ao final de um SELECT.
     *
     * É chamado pelo get() após compile_select() e acrescenta ao SQL
     * a instrução de bloqueio específica de cada banco:
     *   - SQL Server: WITH (UPDLOCK, ROWLOCK)
     *   - MySQL:      FOR UPDATE
     *
     * Retorna string vazia quando useLock = false.
     */
    abstract public function compile_lock(builder $query): string;

    /**
     * Compila a cláusula WHERE completa (com o prefixo " WHERE ").
     */
    public function compile_wheres(builder $query): string
    {
        $conditions = $this->compile_conditions($query);

        // Soft delete: as condições do usuário vão entre parênteses para que um
        // OR dentro delas não "escape" do filtro deleted_at IS NULL.
        $softDelete = $query->soft_delete_condition();

        if ($softDelete !== '') {
            $conditions = $conditions === '' ? $softDelete : "({$conditions}) AND {$softDelete}";
        }

        return $conditions === '' ? '' : ' WHERE ' . $conditions;
    }

    /**
     * Compila apenas as condições (sem " WHERE "), respeitando a ordem e os
     * conectores AND/OR de cada entrada. Usado também pelos grupos aninhados.
     */
    public function compile_conditions(builder $query): string
    {
        $sql = '';

        foreach ($query->get_wheres() as $index => $where) {
            $boolean = strtoupper((string) ($where['boolean'] ?? 'AND')) === 'OR' ? 'OR' : 'AND';
            $lead    = $index === 0 ? '' : " {$boolean} ";

            $sql .= $lead . $this->compile_where($where);
        }

        return $sql;
    }

    /**
     * Traduz uma entrada de $wheres para SQL. Os valores nunca são concatenados:
     * cada um vira um placeholder (?) cujo binding já foi empilhado pelo builder.
     */
    protected function compile_where(array $where): string
    {
        $not = !empty($where['not']) ? 'NOT ' : '';

        switch ($where['type']) {
            case 'nested':
                return "{$not}(" . $where['query']->compile_wheres_raw() . ')';

            case 'null':
                return "{$where['column']} IS {$not}NULL";

            case 'in':
                $placeholders = implode(', ', array_fill(0, count($where['values']), '?'));

                return "{$where['column']} {$not}IN ({$placeholders})";

            case 'between':
                return "{$where['column']} {$not}BETWEEN ? AND ?";

            case 'column':
                $operator = $where['operator'] ?? '=';

                return "{$where['first']} {$operator} {$where['second']}";

            case 'date':
                return $this->compile_date_column($where['column']) . " {$where['operator']} ?";

            case 'date_part':
                return $this->compile_date_part($where['part'], $where['column']) . " {$where['operator']} ?";

            case 'like':
                return $this->compile_like($where['column'], !empty($where['not']), !empty($where['case_sensitive']));

            case 'raw':
                return $where['sql'];

            case 'Exists':
            case 'NotExists':
                $prefix = $where['type'] === 'NotExists' ? 'NOT ' : '';

                return "{$prefix}EXISTS (" . $where['query']->to_sql() . ')';

            case 'sub':
                return "{$where['column']} {$where['operator']} (" . $where['query']->to_sql() . ')';

            default:
                return "{$where['column']} {$where['operator']} ?";
        }
    }

    /**
     * Extrai apenas a parte DATE de uma coluna datetime.
     * MySQL e PostgreSQL usam DATE(); SQL Server sobrescreve com CAST.
     */
    protected function compile_date_column(string $column): string
    {
        return "DATE({$column})";
    }

    /**
     * Extrai dia/mês/ano de uma coluna datetime.
     * Padrão (MySQL): DAY(col), MONTH(col), YEAR(col).
     *
     * @param string $part   day | month | year
     * @param string $column Coluna já tratada por resolve_where_column().
     */
    protected function compile_date_part(string $part, string $column): string
    {
        return strtoupper($part) . "({$column})";
    }

    /**
     * Compila LIKE / NOT LIKE.
     * Padrão (MySQL): sem diferenciar maiúsculas usa a collation da coluna;
     * diferenciando compara em binário (CAST ... AS BINARY).
     */
    protected function compile_like(string $column, bool $not, bool $case_sensitive): string
    {
        $operator = $not ? 'NOT LIKE' : 'LIKE';

        if ($case_sensitive) {
            return "CAST({$column} AS BINARY) {$operator} CAST(? AS BINARY)";
        }

        return "{$column} {$operator} ?";
    }
}
