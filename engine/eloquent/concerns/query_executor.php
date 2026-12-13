<?php

namespace MUCRM\engine\eloquent\concerns;

/**
 * Trait query_executor
 *
 * Fornece os comandos de escrita e leitura direta ao banco de dados para o Query builder:
 * INSERT, UPDATE, DELETE, COUNT, SELECT por PK (find), e criação em lote (insert).
 *
 * Toda chamada executa via PDO e retorna resultados tipados ou lança exceções rastreáveis.
 *
 * Utilizado exclusivamente por {@see \MUCRM\engine\eloquent\builder}.
 *
 * ── Propriedades herdadas de builder ──────────────────────────────────────────
 * @property mixed        $db          Instância PDO da conexão ativa.
 * @property string       $table       Nome da tabela principal da query.
 * @property string       $primaryKey  Nome da coluna da chave primária.
 * @property array        $wheres      Condições WHERE registradas.
 * @property array        $bindings    Parâmetros vinculados (\? placeholders).
 * @property array        $joinBindings Bindings dos JOINs (join_raw / left_join_raw).
 * @property string       $modelClass  FQCN da classe de model para hidratação.
 * @property array        $columns     Colunas selecionadas no SELECT.
 * @property array        $with        Relações para Eager Loading.
 * @property array        $withCounts  Relações para contagem via with_count().
 * @property \MUCRM\engine\eloquent\query\grammar $grammar Gramática SQL ativa.
 * @property ?string      $softDeleteColumn Coluna de soft delete (null = sem soft delete).
 * @property bool         $forceDeleting    true durante force_delete().
 *
 * ── Métodos herdados de builder / builds_queries ─────────────────────────────
 * @method bool uses_soft_deletes()                              Indica se a query usa soft delete.
 * @method \MUCRM\engine\eloquent\builder where(mixed $col, mixed $op, mixed $val)  Adiciona WHERE.
 * @method \MUCRM\engine\eloquent\builder clone_query()         Clona o builder preservando o estado.
 * @method array get_final_bindings()                            Retorna todos os bindings.
 * @method \MUCRM\engine\eloquent\builder select(mixed ...$c) Define as colunas do SELECT.
 * @method \MUCRM\engine\eloquent\builder limit(int $value)    Define o limite de registros.
 *
 * ── Métodos herdados de sanitize_identifier ──────────────────────────────────
 * @method string sanitize_identifier(string $value)           Escapa um identificador (coluna/tabela).
 */
trait query_executor
{
    /**
     * Define a chave primária para o builder.
     * @param string $key
     * @return \MUCRM\engine\eloquent\builder
     */
    public function set_primary_key(string $key): \MUCRM\engine\eloquent\builder
    {
        $this->primaryKey = $key;

        return $this;
    }

    /**
    * Define as colunas para o SELECT.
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
     * Define colunas do SELECT com expressão SQL bruta.
     *
     * Substitui o SELECT atual quando ainda é ["*"]; caso contrário, acumula.
     * Bindings (?) da expressão são executados antes dos bindings de WHERE.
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
     * Tenta encontrar um único registro baseando-se no valor da Chave Primária.
     *
     * @param mixed $value O valor do ID (inteiro, string).
     * @return \MUCRM\engine\eloquent\model|\stdClass|null O registro localizado ou null.
     */
    public function find($value)
    {
        return $this->where($this->primaryKey, '=', $value)->first();
    }

    /**
     * Busca um registro pelo ID ou falha de forma ruidosa (lançando exceção).
     *
     * @param mixed $value O valor do ID procurado.
     * @return \MUCRM\engine\eloquent\model|\stdClass A instância encontrada no banco de dados.
     * @throws \Exception Se o ID não constar na base.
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
    * Insere um novo registro no banco de dados.
    *
    * @param array $attributes Array associativo com os pares coluna => valor para inserção.
    * @return bool Retorna true em caso de sucesso.
    * @throws \Exception|\Throwable Lança uma exceção se a inserção falhar.
    */
    public function insert(array $attributes): bool
    {
        // Nada para gravar (lista de linhas vazia).
        if ($attributes === []) {
            $this->reset_builder();

            return true;
        }

        // Lista de linhas: insert([[...], [...]]) grava em lote (ver handles_volume).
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
     * Retorna a contagem (COUNT) matemática e escalar das linhas da query.
     *
     * Utiliza agrupamento seguro das bindings locais e aninhadas para calcular
     * a quantidade exata retornada pela consulta.
     *
     * @return int A quantidade de registros que satisfazem o `where`.
     * @throws \Exception|\Throwable Em caso de falha de execução SQL.
     */
    public function count(): int
    {
        // GROUP BY, HAVING ou DISTINCT: conta as linhas que a query devolveria.
        if ($this->group !== '' || $this->havings !== [] || $this->distinct) {
            return (int) $this->aggregate_over_subquery('COUNT', '*');
        }

        $table = $this->sanitize_identifier($this->table);
        $joins = !empty($this->get_joins()) ? ' ' . implode(' ', $this->get_joins()) : '';
        $where = $this->grammar->compile_wheres($this);

        if ($joins !== '') {
            // JOINs podem duplicar linhas — conta distinct da PK da tabela base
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
     * Atalho para inserir e retornar o modelo instanciado.
     *
     * Este método encapsula o `insert` seguido de uma busca para retornar a
     * instância recém-criada. É a principal forma de persistir um novo registro
     * com Active Record.
     *
     * @param array $attributes Os atributos do novo registro.
     * @return \MUCRM\engine\eloquent\model|\stdClass|bool Retorna a instância hidratada do novo registro, ou booleano em caso de falha.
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
     * Atualiza registros no banco de dados.
     *
     * @param array $attributes Array associativo com os pares coluna => valor para atualização.
     * @param mixed $id ID opcional do registro para atualização direta. Se omitido, aplica os wheres atuais.
     * @return bool Retorna true em caso de sucesso.
     * @throws \Exception Se o update for chamado sem condições (WHERE), por segurança.
     * @throws \Throwable Se ocorrer um erro durante a execução da query.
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

        // O escopo global sozinho não conta: update em massa precisa de condição.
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
     * Incrementa atomicamente uma coluna via UPDATE col = col + $amount.
     *
     * @param string $column  Nome da coluna.
     * @param int    $amount  Quantidade a somar (padrão 1).
     * @return bool
     * @throws \Exception Se chamado sem WHERE.
     */
    public function increment(string $column, int $amount = 1): bool
    {
        return $this->adjust_column($column, $amount);
    }

    /**
     * Decrementa atomicamente uma coluna via UPDATE col = col - $amount.
     *
     * @param string $column  Nome da coluna.
     * @param int    $amount  Quantidade a subtrair (padrão 1).
     * @return bool
     * @throws \Exception Se chamado sem WHERE.
     */
    public function decrement(string $column, int $amount = 1): bool
    {
        return $this->adjust_column($column, -$amount);
    }

    /**
     * Aplica incremento/decremento atômico na coluna informada.
     *
     * @param string $column
     * @param int    $amount Positivo incrementa; negativo decrementa.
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
     * Deleta registros do banco de dados.
     *
     * @param mixed $id ID opcional do registro para deleção direta. Se omitido, aplica os wheres atuais.
     * @return bool Retorna true em caso de sucesso.
     * @throws \Exception Se a deleção for chamada sem condições (WHERE), para evitar truncamento acidental.
     * @throws \Throwable Se ocorrer um erro durante a execução da query.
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

        // Tabela com soft delete: marca deleted_at em vez de apagar (force_delete() apaga).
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
     * Compila as condições WHERE sem o prefixo WHERE.
     * @return string
     */
    public function compile_wheres_raw(): string
    {
        // Remove só o prefixo: subqueries (EXISTS) também contêm " WHERE ".
        return $this->grammar->compile_conditions($this);
    }

    /**
     * Bindings na ordem do SQL: SELECT (select_raw), JOIN (join_raw), WHERE e HAVING.
     *
     * Grupos aninhados, EXISTS e subqueries têm seus bindings copiados para
     * $this->bindings no momento em que são adicionados (flag 'merged'),
     * preservando a posição dos placeholders.
     *
     * @return array
     */
    public function get_final_bindings(): array
    {
        return array_merge($this->selectBindings, $this->joinBindings, $this->get_where_bindings(), $this->havingBindings);
    }

    /**
     * Bindings apenas de WHERE/EXISTS (sem select_raw e sem JOIN) — usado por count()/update.
     */
    public function get_where_bindings(): array
    {
        $all = $this->bindings;

        foreach ($this->wheres as $w) {
            // Compatibilidade: entradas antigas sem a flag 'merged' (bindings não copiados).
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
