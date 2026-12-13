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

        $sql .= $this->compile_having($query);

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

    /**
     * Cláusula HAVING (com o prefixo " HAVING "), ou '' quando não há condições.
     * Cada condição já vem montada pelo builder, com ? no lugar dos valores.
     */
    public function compile_having(builder $query): string
    {
        $sql = '';

        foreach ($query->get_havings() as $index => $having) {
            $lead = $index === 0 ? '' : ' ' . $having['boolean'] . ' ';
            $sql .= $lead . $having['sql'];
        }

        return $sql === '' ? '' : ' HAVING ' . $sql;
    }

    /**
     * Início do SELECT: "SELECT " ou "SELECT DISTINCT ".
     */
    protected function select_keyword(builder $query): string
    {
        return $query->is_distinct() ? 'SELECT DISTINCT ' : 'SELECT ';
    }

    /**
     * Expressão de um agregado: SUM(coluna), AVG(coluna), MIN, MAX, COUNT.
     * A coluna já chega escapada. O SQL Server sobrescreve o AVG.
     */
    public function compile_aggregate(string $function, string $column): string
    {
        return "{$function}({$column})";
    }

    /**
     * Quantos ? cabem num INSERT/upsert em lote. MySQL e PostgreSQL aceitam
     * 65535; 30000 deixa folga e cabe também no SQLite dos testes.
     */
    public function max_insert_parameters(): int
    {
        return 30000;
    }

    /**
     * Quantas linhas vão em um único INSERT/upsert em lote. O SQL Server não
     * aceita mais de 1000 linhas num VALUES; os outros bancos usam o mesmo teto
     * para o comando não ficar grande demais (max_allowed_packet do MySQL).
     */
    public function max_insert_rows(): int
    {
        return 1000;
    }

    /**
     * true quando os valores de INSERT/upsert em lote devem ir como texto.
     * Só o SQL Server precisa (ver sql_server_grammar).
     */
    public function binds_bulk_values_as_text(): bool
    {
        return false;
    }

    /**
     * "(?, ?), (?, ?)": os placeholders de $rows linhas com $columns colunas.
     */
    public function compile_insert_values(int $columns, int $rows): string
    {
        $row = '(' . implode(', ', array_fill(0, $columns, '?')) . ')';

        return implode(', ', array_fill(0, $rows, $row));
    }

    /**
     * INSERT de várias linhas: INSERT INTO t (a, b) VALUES (?, ?), (?, ?).
     *
     * @param string       $table   Tabela já escapada.
     * @param list<string> $columns Colunas já escapadas.
     */
    public function compile_insert_many(string $table, array $columns, int $rows): string
    {
        return "INSERT INTO {$table} (" . implode(', ', $columns) . ') VALUES '
            . $this->compile_insert_values(count($columns), $rows);
    }

    /**
     * Grava várias linhas atualizando as que já existem pela chave única.
     *
     * @param string       $table    Tabela já escapada.
     * @param list<string> $columns  Colunas de cada linha, já escapadas.
     * @param int          $rows     Quantas linhas vão no comando.
     * @param list<string> $uniqueBy Colunas da chave única, já escapadas.
     * @param list<string> $update   Colunas atualizadas quando a linha existe (pode ser vazia).
     */
    abstract public function compile_upsert(string $table, array $columns, int $rows, array $uniqueBy, array $update): string;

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
        // Escopos globais (ex.: a empresa) ficam no começo das condições, cada um
        // entre parênteses; as condições da consulta vêm depois, também entre
        // parênteses, para que um OR delas não "escape" do escopo.
        $scopes = [];
        $user   = [];

        foreach ($query->get_wheres() as $where) {
            if (isset($where['scope'])) {
                $scopes[] = $this->compile_where($where);
            } else {
                $user[] = $where;
            }
        }

        $conditions = $this->compile_where_list($user);

        if ($scopes !== []) {
            $fixed      = implode(' AND ', $scopes);
            $conditions = $conditions === '' ? $fixed : "{$fixed} AND ({$conditions})";
        }

        // Soft delete: pelo mesmo motivo, as condições do usuário vão entre
        // parênteses antes do filtro deleted_at IS NULL.
        $softDelete = $query->soft_delete_condition();

        if ($softDelete !== '') {
            $conditions = match (true) {
                $conditions === '' => $softDelete,
                $scopes !== []     => "{$conditions} AND {$softDelete}",
                default            => "({$conditions}) AND {$softDelete}",
            };
        }

        return $conditions === '' ? '' : ' WHERE ' . $conditions;
    }

    /**
     * Compila apenas as condições (sem " WHERE "), respeitando a ordem e os
     * conectores AND/OR de cada entrada. Usado também pelos grupos aninhados.
     */
    public function compile_conditions(builder $query): string
    {
        return $this->compile_where_list($query->get_wheres());
    }

    /**
     * Junta uma lista de condições com os conectores AND/OR de cada uma.
     */
    protected function compile_where_list(array $wheres): string
    {
        $sql = '';

        foreach (array_values($wheres) as $index => $where) {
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
                $first    = empty($where['first_as_text']) ? $where['first'] : $this->cast_as_text($where['first']);

                return "{$first} {$operator} {$where['second']}";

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
     * Coluna convertida em texto, para comparar com uma coluna de texto (a chave do
     * dono com o id de uma polimórfica). MySQL: sem conversão — ele já compara texto
     * com número, e um CAST traria a collation da conexão ("Illegal mix of collations").
     */
    public function cast_as_text(string $column): string
    {
        return $column;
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
