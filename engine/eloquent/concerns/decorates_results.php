<?php

namespace MUCRM\engine\eloquent\concerns;

use MUCRM\engine\eloquent\model;

/**
 * Trait decorates_results
 *
 * Adiciona os métodos de execução final das consultas ao Query builder:
 * get(), first(), first_or_fail(), paginate() e exists().
 *
 * Hidrata os resultados do PDO em instâncias do model configurado,
 * dispara Eager Loading e Relationship Counts quando solicitados.
 *
 * Utilizado exclusivamente por {@see \MUCRM\engine\eloquent\builder}.
 *
 * ── Propriedades herdadas de builder ──────────────────────────────────────────
 * @property mixed        $db            Conexão PDO com o banco de dados.
 * @property string       $table         Nome da tabela principal da query.
 * @property string       $modelClass    FQCN da classe de model para hidratação.
 * @property string       $primaryKey    Nome da coluna da chave primária.
 * @property array        $columns       Colunas selecionadas para o SELECT.
 * @property array        $wheres        Condições WHERE registradas.
 * @property array        $bindings      Parâmetros vinculados às condições WHERE.
 * @property array        $joins         Cláusulas JOIN registradas.
 * @property string       $order         Cláusula ORDER BY compilada.
 * @property string       $group         Cláusula GROUP BY compilada.
 * @property int|null     $limit         Limite de registros (LIMIT / TOP N).
 * @property int|null     $offset        Deslocamento de registros (OFFSET).
 * @property array        $with          Relações para Eager Loading.
 * @property array        $withCounts    Relações para contagem via with_count().
 * @property bool         $useLock       Se true, emite cláusula de lock pessímista.
 * @property \MUCRM\engine\eloquent\query\grammar $grammar Gramática SQL ativa.
 *
 * ── Métodos herdados de builder / builds_queries ─────────────────────────────
 * @method \MUCRM\engine\eloquent\builder clone_query()         Clona o builder preservando o estado atual.
 * @method \MUCRM\engine\eloquent\builder limit(int $value)    Define o limite de registros.
 * @method array get_final_bindings()                            Retorna todos os bindings (incluindo subqueries).
 * @method \MUCRM\engine\eloquent\builder select(mixed ...$c) Define as colunas do SELECT.
 *
 * ── Métodos herdados de queries_relationships ───────────────────────────────
 * @method array eager_load_relations(array $models)            Carrega relações via Eager Loading.
 * @method array apply_counts(array $models)                   Injeta contagens de relações nos models.
 */
trait decorates_results
{
    /**
     * Verifica se existe algum registro que corresponda às condições da query.
     *
     * Executa a consulta limitando a 1 resultado para otimizar o desempenho
     * de verificações de existência no banco de dados.
     *
     * @return bool Retorna true se houver ao menos um registro, false caso contrário.
     */
    public function exists(): bool
    {
        // Com GROUP BY ou HAVING não dá para trocar as colunas pela PK: conta os grupos.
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
        // Sanitiza aqui: compile_columns assume identificadores já envelopados ([col] / `col`).
        // Com JOIN a PK vai qualificada, senão a coluna fica ambígua (como em count()).
        $pk         = empty($this->joins) ? $this->primaryKey : $this->table . '.' . $this->primaryKey;
        $q->columns = [$this->sanitize_identifier($pk)];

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
     * Executa a declaração final do comando SQL e recupera todos os resultados.
     *
     * Compila o SELECT via gramática (inclui TOP/ROW_NUMBER para SQL Server 2008
     * ou LIMIT/OFFSET para MySQL), acrescenta o lock pessímista se ativado via
     * lock_for_update(), converte os arrays do PDO em instâncias do model e dispara
     * Eager Loading e Relationship Counts.
     *
     * @return \MUCRM\engine\eloquent\relations\collection<int, \stdClass|model>
     * @throws \Exception|\Throwable
     */
    public function get(): \MUCRM\engine\eloquent\relations\collection
    {
        $sql = $this->grammar->compile_select($this) . $this->grammar->compile_lock($this);

        try {
            $stmt = $this->db->prepare($sql);

            $finalBindings = $this->get_final_bindings();

            foreach ($finalBindings as $index => $value) {
                $paramIndex = $index + 1;

                if (is_int($value)) {
                    $stmt->bindValue($paramIndex, $value, \PDO::PARAM_INT);
                } elseif (is_bool($value)) {
                    $stmt->bindValue($paramIndex, $value ? 1 : 0, \PDO::PARAM_INT);
                } elseif (is_null($value)) {
                    $stmt->bindValue($paramIndex, null, \PDO::PARAM_NULL);
                } else {
                    $stmt->bindValue($paramIndex, $value, \PDO::PARAM_STR);
                }
            }

            $stmt->execute();

            $results = $stmt->fetchAll(\PDO::FETCH_ASSOC);

            // Remove a coluna de controle injetada pelo ROW_NUMBER() do sql_server_grammar
            // quando a paginação é feita via subquery (SQL Server 2008+).
            // Não tem efeito em MySQL nem em queries sem paginação (a chave simplesmente não existe).
            $results = array_map(static function (array $row): array {
                unset($row['__row_num__']);

                return $row;
            }, $results);

            $modelClass = $this->modelClass;
            $models     = array_map(function ($attributes) use ($modelClass) {
                return ($modelClass === \stdClass::class) ? (object) $attributes : new $modelClass($attributes, true);
            }, $results);

            // Models vindos de uma lista: em modo debug o lazy loading neles é bloqueado (N+1).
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
                'bindings' => $this->bindings,
                'table'    => $this->table,
                'message'  => $e->getMessage(),
            ]);

            $this->reset_builder();

            throw $e;
        }
    }

    /**
     * Executa a consulta com LIMIT 1 e retorna o primeiro registro via fetch() único.
     *
     * Evita carregar uma Collection completa em memória — usa PDO::fetch() direto.
     *
     * @return model|\stdClass|null
     */
    public function first(): mixed
    {
        $this->limit = 1;

        $sql = $this->grammar->compile_select($this) . $this->grammar->compile_lock($this);

        try {
            $stmt = $this->db->prepare($sql);

            $finalBindings = $this->get_final_bindings();

            foreach ($finalBindings as $index => $value) {
                $paramIndex = $index + 1;

                if (is_int($value)) {
                    $stmt->bindValue($paramIndex, $value, \PDO::PARAM_INT);
                } elseif (is_bool($value)) {
                    $stmt->bindValue($paramIndex, $value ? 1 : 0, \PDO::PARAM_INT);
                } elseif (is_null($value)) {
                    $stmt->bindValue($paramIndex, null, \PDO::PARAM_NULL);
                } else {
                    $stmt->bindValue($paramIndex, $value, \PDO::PARAM_STR);
                }
            }

            $stmt->execute();

            $row = $stmt->fetch(\PDO::FETCH_ASSOC);

            if ($row === false) {
                $this->reset_builder();

                return null;
            }

            unset($row['__row_num__']);

            $modelClass = $this->modelClass;
            $model      = ($modelClass === \stdClass::class)
                ? (object) $row
                : new $modelClass($row, true);

            $models = [$model];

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
                'bindings' => $this->bindings,
                'table'    => $this->table,
                'message'  => $e->getMessage(),
            ]);

            $this->reset_builder();

            throw $e;
        }
    }

    /**
     * Executa a query, serializa o resultado em JSON e emite a Response HTTP.
     *
     * Uso: return post::where('active', true)->limit(5)->json();
     *
     * @param int   $code    Código HTTP (padrão 200).
     * @param array $headers Cabeçalhos adicionais.
     * @return never
     */
    public function json(int $code = 200, array $headers = []): never
    {
        $results = $this->get();

        request()->json($results, $code, $headers);
    }

    /**
     * Tenta buscar o primeiro registro, mas lança uma exceção caso a query não encontre nada.
     *
     * Útil para exibir páginas "404 Not Found" instantaneamente em Controllers.
     *
     * @return model|\stdClass A instância encontrada.
     * @throws \Exception Se nenhum registro corresponder à busca.
     */
    public function first_or_fail()
    {
        $result = $this->first();

        if (!$result) {
            throw new \Exception("MUCRM Game Framework: Registro não encontrado para os critérios informados.");
        }

        return $result;
    }

    /**
     * Pagina os resultados da query.
     * Calcula o total de registros e aplica LIMIT e OFFSET automaticamente.
     *
     * @param int $perPage Quantidade de registros por página (padrão: 10).
     * @param int|null $page Página atual. Se nulo, tentará pegar de $_GET['page'].
     * @return \MUCRM\engine\eloquent\pagination Objeto de paginação com os itens e meta-dados.
     */
    public function paginate(int $perPage = 10, ?int $page = null): \MUCRM\engine\eloquent\pagination
    {
        // Pega a página atual
        $page = $page ?? (int) ($_GET['page'] ?? 1);
        $page = max(1, $page);

        // Teto de segurança contra DoS por memória (perPage vindo da query string)
        $perPage = max(1, min($perPage, 100));

        // Clona o builder para contar os totais sem perder os Wheres atuais
        $countBuilder             = $this->clone_query();
        $countBuilder->limit      = null;
        $countBuilder->offset     = null;
        $countBuilder->with       = [];
        $countBuilder->withCounts = [];

        $total = $countBuilder->count();

        // Matemática de segurança (não deixa acessar página que não existe)
        $pages = (int) ceil($total / $perPage);

        if ($page > $pages && $pages > 0) {
            $page = $pages;
        }

        // Desempate estável pela PK: evita o mesmo registro em páginas diferentes
        // quando o ORDER BY tem valores repetidos (ex.: vários itens com o mesmo price).
        $this->ensure_stable_pagination_order();

        // Aplica os limites para buscar apenas os dados da página
        $this->limit  = $perPage;
        $this->offset = ($page - 1) * $perPage;

        // Executa a query
        $items = $this->get();

        return new \MUCRM\engine\eloquent\pagination($items, $total, $perPage, $page);
    }

    /**
     * Garante ORDER BY determinístico na paginação.
     *
     * Sem um critério único de desempate, o banco pode reordenar empates
     * (vários itens com o mesmo price) e repetir/pular registros entre páginas.
     */
    protected function ensure_stable_pagination_order(): void
    {
        // Com GROUP BY ou DISTINCT a PK pode não ser válida na cláusula ORDER BY
        if (!empty($this->group) || $this->distinct) {
            return;
        }

        $pk = $this->primaryKey ?: 'id';

        // Com JOIN, qualifica a coluna para evitar ambiguidade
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
     * Limpa o estado do builder para a próxima consulta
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

        // A consulta limpa continua com os escopos globais do model.
        $this->apply_global_scopes();
    }
}
