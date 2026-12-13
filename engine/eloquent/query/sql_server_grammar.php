<?php

namespace MUCRM\engine\eloquent\query;

use MUCRM\engine\eloquent\builder;

/**
 * Gramática SQL Server
 *
 * Implementa a compilação de queries SQL compatível com SQL Server 2005/2008.
 *
 * Diferenças em relação à gramática genérica:
 *
 * 1) Identificadores escapados com colchetes:  [coluna], [tabela]
 *
 * 2) Três cenários de compilação do SELECT:
 *    - Sem limit/offset  → SELECT simples
 *    - Com limit, sem offset → SELECT TOP N ...
 *    - Com limit E offset → Subquery com ROW_NUMBER() OVER (ORDER BY ...)
 *      (compatível com SQL Server 2008; evita OFFSET/FETCH NEXT do 2012+)
 *
 * 3) Lock pessímista via hint de tabela:
 *    SELECT [col] FROM [tabela] WITH (UPDLOCK, ROWLOCK) WHERE ...
 *    O hint vai após o FROM, antes dos JOINs e WHERE.
 *    Não compatível com paginação via ROW_NUMBER() — lança \Exception.
 */
class sql_server_grammar extends grammar
{
    // ─── Identificadores ────────────────────────────────────────────────────

    /**
     * Envolve um identificador com colchetes para SQL Server.
     * O asterisco (*) é preservado sem escaping (usado em SELECT *).
     */
    public function wrap(string $value): string
    {
        if ($value === '*') {
            return $value;
        }

        return '[' . str_replace(']', ']]', $value) . ']';
    }

    /**
     * Monta o SELECT completo compatível com SQL Server 2008.
     *
     * Três cenários:
     *
     * 1) Sem limit e sem offset → SELECT simples (padrão da gramática base).
     *
     * 2) Com limit, sem offset  → SELECT TOP N ...
     *    Usado por first()/take() sem paginação.
     *
     * 3) Com limit E offset (incluindo 0) → Subquery com ROW_NUMBER() OVER (ORDER BY ...)
     *    compatível com SQL Server 2005/2008 (não usa OFFSET/FETCH NEXT que
     *    só existe a partir do SQL Server 2012).
     *    A página 1 também usa ROW_NUMBER() para a ordem coincidir com as demais.
     */
    public function compile_select(builder $query): string
    {
        $limit  = $query->get_limit();
        $offset = $query->get_offset();

        // Cenário 3 — paginação real com ROW_NUMBER()
        // Inclui offset = 0 (página 1). TOP e ROW_NUMBER() podem desempatar
        // a mesma ORDER BY de formas diferentes e repetir/pular itens.
        if ($limit !== null && $limit > 0 && $offset !== null && $offset >= 0) {

            // lock_for_update() é incompatível com subquery ROW_NUMBER() no SQL Server 2008.
            // O hint WITH (UPDLOCK, ROWLOCK) não pode ser aplicado dentro de uma subquery.
            if ($query->useLock) {
                throw new \Exception(
                    'lockForUpdate() não é compatível com paginate() no SQL Server 2008. ' .
                    'Utilize lockForUpdate() apenas com first() ou get() sem offset.'
                );
            }

            return $this->compile_row_number_select($query);
        }

        // Cenários 1 e 2 — query normal (TOP N fica embutido em compile_columns)
        return $this->compile_base_select($query) . $this->compile_limit_offset($query);
    }

    /**
     * Sobrescreve o compile_base_select da grammar base para injetar o lock hint
     * WITH (UPDLOCK, ROWLOCK) logo após o nome da tabela no FROM, que é a posição
     * correta no SQL Server. Fazer append ao final do SQL seria SQL inválido.
     *
     * SQL gerado com lock:
     *   SELECT [col] FROM [tabela] WITH (UPDLOCK, ROWLOCK) WHERE ...
     *
     * SQL gerado sem lock:
     *   SELECT [col] FROM [tabela] WHERE ...
     */
    protected function compile_base_select(builder $query): string
    {
        $sql = $this->compile_columns($query);
        $sql .= ' FROM ' . $this->wrap($query->get_table());

        // Lock hint do SQL Server: AFTER FROM table, BEFORE JOINs e WHERE
        if ($query->useLock) {
            $sql .= ' WITH (UPDLOCK, ROWLOCK)';
        }

        if (!empty($query->get_joins())) {
            $sql .= ' ' . implode(' ', $query->get_joins());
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
     * Gera paginação via ROW_NUMBER() OVER (ORDER BY ...) para SQL Server 2008.
     *
     * SQL gerado (exemplo: página 2, 10 por página → offset=10, limit=10):
     *
     *   SELECT [col1], [col2]
     *   FROM (
     *       SELECT [col1], [col2],
     *              ROW_NUMBER() OVER (ORDER BY [id] ASC) AS [__row_num__]
     *       FROM [tabela]
     *       [LEFT JOIN ...]
     *       WHERE ...
     *       GROUP BY ...
     *   ) AS [__paged__]
     *   WHERE [__row_num__] BETWEEN 11 AND 20
     *
     * Observações:
     *  - O ORDER BY global é movido para dentro do OVER() e não aparece na
     *    query externa, evitando erros do SQL Server com ORDER BY em subqueries.
     *  - Se não houver ORDER BY definido, usa (SELECT NULL) como fallback
     *    (ROW_NUMBER() exige ORDER BY obrigatoriamente).
     *  - rowStart = offset + 1, rowEnd = offset + limit.
     *  - O alias [__row_num__] é genérico o bastante para não colidir com
     *    colunas reais de negócio.
     */
    protected function compile_row_number_select(builder $query): string
    {
        $limit  = $query->get_limit();
        $offset = $query->get_offset();

        $rowStart = $offset + 1;
        $rowEnd   = $offset + $limit;

        // Colunas já sanitizadas/wrapadas pelo sanitize_identifier() — não chamar wrap() de novo.
        $outerColumns = implode(', ', $query->get_columns());

        // DISTINCT com ROW_NUMBER() não funciona: o número de cada linha é único e
        // o DISTINCT não descarta nada. Agrupar pelas mesmas colunas dá o mesmo
        // resultado, e o ROW_NUMBER() é calculado depois do GROUP BY.
        $group = $query->get_group();

        if ($query->is_distinct()) {
            $group = $this->distinct_as_group_by($query);
        }

        // Colunas da subquery interna: mesmas + ROW_NUMBER() como coluna extra
        $innerColumns = $outerColumns
            . ', ROW_NUMBER() OVER (ORDER BY '
            . $this->compile_order_raw($query)
            . ') AS [__row_num__]';

        // Subquery interna: Não inclui ORDER BY global aqui (já está no OVER()) nem LIMIT/OFFSET.
        $inner = "SELECT {$innerColumns}";
        $inner .= " FROM " . $this->wrap($query->get_table());

        if (!empty($query->get_joins())) {
            $inner .= " " . implode(" ", $query->get_joins());
        }

        $inner .= $this->compile_wheres($query);
        $inner .= $group;
        $inner .= $this->compile_having($query);

        // Query externa — ORDER BY __row_num__ garante a mesma ordem do OVER()
        // (SQL Server não preserva ordem da subquery sem ORDER BY na query externa).
        $sql = "SELECT {$outerColumns}";
        $sql .= " FROM ({$inner}) AS [__paged__]";
        $sql .= " WHERE [__row_num__] BETWEEN {$rowStart} AND {$rowEnd}";
        $sql .= " ORDER BY [__row_num__] ASC";

        return $sql;
    }

    /**
     * Monta a lista de colunas do SELECT.
     *
     * As colunas em $query->get_columns() já foram processadas por sanitize_identifier()
     * no momento da chamada ao select(), portanto já carregam o delimitador correto
     * ([coluna] para SQL Server). NÃO chamar wrap() novamente — causaria duplo wrapping.
     *
     * TOP N é emitido apenas no cenário 2 (limit sem offset).
     * No cenário 3 (limit + offset), este método nunca é chamado diretamente
     * pelo compile_select — a subquery em compile_row_number_select constrói
     * suas próprias colunas manualmente.
     */
    /**
     * " GROUP BY col1, col2" com as colunas do SELECT, para paginar um distinct().
     * Precisa de colunas simples: com * ou expressão não há como agrupar.
     */
    protected function distinct_as_group_by(builder $query): string
    {
        if ($query->get_group() !== '') {
            throw new \LogicException('distinct() com group_by() não pode ser paginado no SQL Server: use só um dos dois.');
        }

        $columns = [];

        foreach ($query->get_columns() as $column) {
            // Tira o apelido: "[name] AS [customer]" agrupa por [name].
            $column = trim(preg_replace('/\s+AS\s+\S+$/i', '', $column));

            if ($column === '*' || str_ends_with($column, '.*') || str_contains($column, '(')) {
                throw new \LogicException('distinct() paginado no SQL Server precisa de colunas simples no select() (sem * nem expressão).');
            }

            $columns[] = $column;
        }

        return ' GROUP BY ' . implode(', ', $columns);
    }

    /**
     * AVG de coluna inteira no SQL Server devolve inteiro (AVG de 1 e 2 dá 1).
     * Multiplicar por 1.0 faz a média sair com casas decimais em qualquer coluna.
     */
    public function compile_aggregate(string $function, string $column): string
    {
        if ($function === 'AVG') {
            return "AVG({$column} * 1.0)";
        }

        return parent::compile_aggregate($function, $column);
    }

    /**
     * O VALUES de várias linhas escolhe um tipo por coluna olhando todas as
     * linhas. Se uma linha manda texto ('10.50') e outra inteiro (10), o SQL
     * Server tenta converter o texto para inteiro e falha. Mandando tudo como
     * texto, a conversão acontece na hora de gravar, já com o tipo da coluna.
     */
    public function binds_bulk_values_as_text(): bool
    {
        return true;
    }

    /**
     * O SQL Server aceita no máximo 2100 parâmetros por comando; 2000 deixa folga.
     */
    public function max_insert_parameters(): int
    {
        return 2000;
    }

    /**
     * MERGE ... WITH (HOLDLOCK): atualiza quem casa pela chave e insere o resto.
     * O HOLDLOCK impede que duas gravações simultâneas insiram a mesma chave.
     * O MERGE precisa terminar com ponto e vírgula.
     */
    public function compile_upsert(string $table, array $columns, int $rows, array $uniqueBy, array $update): string
    {
        $on = [];

        foreach ($uniqueBy as $column) {
            $on[] = "[mucrm_target].{$column} = [mucrm_source].{$column}";
        }

        $sql = "MERGE {$table} WITH (HOLDLOCK) AS [mucrm_target]"
            . ' USING (VALUES ' . $this->compile_insert_values(count($columns), $rows) . ')'
            . ' AS [mucrm_source] (' . implode(', ', $columns) . ')'
            . ' ON ' . implode(' AND ', $on);

        if ($update !== []) {
            $sets = [];

            foreach ($update as $column) {
                $sets[] = "[mucrm_target].{$column} = [mucrm_source].{$column}";
            }

            $sql .= ' WHEN MATCHED THEN UPDATE SET ' . implode(', ', $sets);
        }

        $values = [];

        foreach ($columns as $column) {
            $values[] = "[mucrm_source].{$column}";
        }

        return $sql . ' WHEN NOT MATCHED THEN INSERT (' . implode(', ', $columns) . ') VALUES (' . implode(', ', $values) . ');';
    }

    protected function compile_columns(builder $query): string
    {
        $select = $query->is_distinct() ? 'SELECT DISTINCT ' : 'SELECT ';

        // TOP N: apenas quando há limit mas não há offset (cenário 2)
        if ($query->get_limit() > 0 && !($query->get_offset() > 0)) {
            $select .= "TOP {$query->get_limit()} ";
        }

        return $select . implode(', ', $query->get_columns());
    }

    /**
     * Retorna sempre string vazia no SQL Server 2008:
     *
     * - Cenário 1 (sem limit): nada a acrescentar.
     * - Cenário 2 (TOP N sem offset): o TOP já foi emitido em compile_columns().
     * - Cenário 3 (paginação): toda a lógica está em compile_row_number_select()
     *   e compile_select() nunca chama compile_limit_offset() nesse caso.
     */
    protected function compile_limit_offset(builder $query): string
    {
        return '';
    }

    /**
     * Usa TOP 1 com WITH (ROWLOCK, UPDLOCK, READPAST).
     */
    public function compile_queue_next_job(bool $filterByQueue = false): string
    {
        return "
        SELECT TOP 1 *
        FROM queue_jobs
        WITH (ROWLOCK, UPDLOCK, READPAST)

        WHERE
        (
            reserved_at IS NULL
            OR reserved_at <= :expired
        )

        AND available_at <= :now
        " . ($filterByQueue ? 'AND queue = :queue' : '') . "

        ORDER BY id ASC
    ";
    }

    /**
     * O lock hint do SQL Server é injetado diretamente após o FROM em compile_base_select().
     * Não fazer append ao final do SQL — isso seria SQL inválido no SQL Server.
     * Para paginação com ROW_NUMBER (offset > 0), o lock é bloqueado via exceção
     * em compile_select() antes de chegar aqui.
     */
    public function compile_lock(builder $query): string
    {
        return '';
    }

    /**
     * SQL Server: CAST(coluna AS DATE) para comparar só o dia em colunas datetime.
     */
    protected function compile_date_column(string $column): string
    {
        return "CAST({$column} AS DATE)";
    }

    /**
     * SQL Server: DATEPART(day|month|year, coluna) — disponível desde o SQL Server 2005.
     */
    protected function compile_date_part(string $part, string $column): string
    {
        return "DATEPART({$part}, {$column})";
    }

    /**
     * Sem o CAST, o SQL Server converteria a coluna de texto em número e falharia
     * na primeira linha com UUID ("Conversion failed when converting").
     */
    public function cast_as_text(string $column): string
    {
        return "CAST({$column} AS NVARCHAR(100))";
    }

    /**
     * SQL Server: LIKE segue a collation da coluna (normalmente CI_AS, sem diferenciar
     * maiúsculas). Com $case_sensitive força uma collation CS na comparação.
     */
    protected function compile_like(string $column, bool $not, bool $case_sensitive): string
    {
        $operator = $not ? 'NOT LIKE' : 'LIKE';

        if ($case_sensitive) {
            return "{$column} COLLATE Latin1_General_CS_AS {$operator} ?";
        }

        return "{$column} {$operator} ?";
    }
}
