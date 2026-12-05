<?php

namespace MUCRM\engine\eloquent\concerns;

use Closure;
use MUCRM\engine\eloquent\builder;

/**
 * Trait builds_queries
 *
 * Fornece a interface fluente de construção de queries SQL ao Query builder:
 * JOIN, LEFT JOIN, GROUP BY, GROUP BY RAW, ORDER BY (acumulativo), ORDER BY RAW, LIMIT e OFFSET.
 * As condições WHERE ficam em {@see builds_wheres}.
 *
 * Utilizado exclusivamente por {@see \MUCRM\engine\eloquent\builder}.
 *
 * ── Propriedades herdadas de builder ──────────────────────────────────────────
 * @property array        $wheres    Condições WHERE registradas na query.
 * @property array        $bindings  Parâmetros vinculados (ís placeholders).
 * @property array        $joins     Cláusulas JOIN (INNER, LEFT) registradas.
 * @property array        $columns   Colunas do SELECT.
 * @property string       $order     Cláusula ORDER BY compilada (acumulativa).
 * @property string       $group     Cláusula GROUP BY compilada.
 * @property int|null     $limit     Número máximo de registros retornados.
 * @property int|null     $offset    Deslocamento inicial (paginacão).
 * @property string       $table     Nome da tabela principal da query.
 * @property string       $modelClass FQCN do model para hidratação.
 * @property mixed        $db        Conexão PDO.
 * @property \MUCRM\engine\eloquent\query\grammar $grammar Gramática SQL ativa.
 */
trait builds_queries
{
    use sanitize_identifier;
    use builds_wheres;
    use queries_relationships;

    /**
     * Adiciona uma cláusula INNER JOIN à query.
     *
     * @param string $table A tabela a ser juntada.
     * @param string $first A primeira coluna de comparação (ex: 'users.id').
     * @param string $operator O operador da relação (ex: '=').
     * @param string $second A segunda coluna de comparação (ex: 'posts.user_id').
     * @return builder
     */
    public function join(string $table, string $first, string $operator, string $second): self
    {
        $table    = $this->sanitize_identifier($table);
        $first    = $this->sanitize_identifier($first);
        $second   = $this->sanitize_identifier($second);
        $operator = $this->sanitize_operator($operator);

        $this->joins[] = "INNER JOIN {$table} ON {$first} {$operator} {$second}";

        return $this;
    }

    /**
     * Adiciona uma cláusula LEFT JOIN à query.
     *
     * @param string $table A tabela a ser juntada à esquerda.
     * @param string $first A primeira coluna de comparação.
     * @param string $operator O operador da relação.
     * @param string $second A segunda coluna de comparação.
     * @return builder
     */
    public function left_join(string $table, string $first, string $operator, string $second): self
    {
        $table    = $this->sanitize_identifier($table);
        $first    = $this->sanitize_identifier($first);
        $second   = $this->sanitize_identifier($second);
        $operator = $this->sanitize_operator($operator);

        $this->joins[] = "LEFT JOIN {$table} ON {$first} {$operator} {$second}";

        return $this;
    }

    /**
     * Agrupa os resultados da query por uma ou mais colunas (GROUP BY).
     *
     * @param string|array $columns O nome da(s) coluna(s) a agrupar. Pode ser um array, string com vírgulas ou múltiplos argumentos.
     * @return builder
     */
    public function group_by($columns): self
    {
        // Se passar uma string com vírgulas, transformamos em array
        if (is_string($columns) && str_contains($columns, ',')) {
            $columns = explode(',', $columns);
        }

        $columns     = is_array($columns) ? $columns : func_get_args();
        $finalGroups = [];

        foreach ($columns as $column) {
            if ($column instanceof \MUCRM\engine\eloquent\query\expression) {
                $finalGroups[] = $column->get_value();
            } else {
                $finalGroups[] = $this->sanitize_identifier(trim((string) $column));
            }
        }

        // Monta a string final com as vírgulas e espaços corretos
        $this->group = " GROUP BY " . implode(", ", $finalGroups);

        return $this;
    }

    /**
     * GROUP BY com expressão SQL bruta (sem sanitizar identificadores).
     *
     * @param string $expression Ex: "DATE(created_at)" ou "CONVERT(varchar(10), created_at, 120)"
     * @return builder
     */
    public function group_by_raw(string $expression): self
    {
        $this->group = " GROUP BY {$expression}";

        return $this;
    }

    /**
     * Define a ordenação (ORDER BY) dos resultados.
     *
     * Chamadas múltiplas acumulam colunas separadas por vírgula:
     *   ->order_by('name')->order_by('id', 'DESC')
     *   → ORDER BY [name] ASC, [id] DESC
     *
     * Aceita {@see \MUCRM\engine\eloquent\query\expression} para expressões brutas.
     *
     * @param string|\MUCRM\engine\eloquent\query\expression $column O nome da coluna para ordenar.
     * @param string $direction A direção da ordenação ('ASC' ou 'DESC').
     * @return builder
     */
    public function order_by($column, string $direction = 'ASC'): self
    {
        if ($column instanceof \MUCRM\engine\eloquent\query\expression) {
            $column = $column->get_value();
        } else {
            $column = $this->sanitize_identifier((string) $column);
        }

        $direction = in_array(strtoupper($direction), ['ASC', 'DESC'])
            ? strtoupper($direction)
            : 'ASC';

        if (empty($this->order)) {
            $this->order = " ORDER BY {$column} {$direction}";
        } else {
            // Acumula: substitui o prefixo e adiciona a nova coluna com vírgula
            $this->order .= ", {$column} {$direction}";
        }

        return $this;
    }

    /**
     * ORDER BY com expressão SQL bruta.
     *
     * @param string $expression
     * @param string $direction
     * @return builder
     */
    public function order_by_raw(string $expression, string $direction = 'ASC'): self
    {
        return $this->order_by(new \MUCRM\engine\eloquent\query\expression($expression), $direction);
    }

    /**
     * Atalho para order_by($column, 'ASC').
     *
     * @param string $column
     * @return builder
     */
    public function asc(string $column): self
    {
        return $this->order_by($column, 'ASC');
    }

    /**
     * Atalho para order_by($column, 'DESC').
     *
     * @param string $column
     * @return builder
     */
    public function desc(string $column): self
    {
        return $this->order_by($column, 'DESC');
    }

    /**
     * Limita a quantidade de registros retornados (LIMIT).
     *
     * @param int $value O limite numérico de linhas.
     * @return builder
     */
    public function limit(int $value): self
    {
        $this->limit = (int) $value;

        return $this;
    }

    /**
     * Define o offset de início da query (OFFSET), para uso em paginações.
     *
     * @param int $value O número de registros para ignorar antes de iniciar o retorno.
     * @return builder
     */
    public function offset(int $value): self
    {
        $this->offset = (int) $value;

        return $this;
    }

    /**
     * Compila e retorna a query SQL bruta gerada pelo builder.
     *
     * @return string A string da query SQL compilada (sem os bindings injetados).
     */
    public function to_sql(): string
    {
        return $this->grammar->compile_select($this) . $this->grammar->compile_lock($this);
    }

    /**
     * Obtém os valores vinculados (bindings) da query atual.
     *
     * @return array Array contendo todos os valores dos parâmetros da query.
     */
    public function get_bindings(): array
    {
        return $this->bindings;
    }

}
