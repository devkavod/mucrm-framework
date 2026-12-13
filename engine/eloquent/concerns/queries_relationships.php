<?php

namespace MUCRM\engine\eloquent\concerns;

use Closure;
use Exception;

/**
 * Trait queries_relationships
 *
 * Responsável pelas operações de Eager Loading e restrições de query baseadas
 * em relacionamentos entre models:
 *
 * - with(): carregamento ávido de relações (has_one, has_many, belongs_to, belongs_to_many).
 * - with_count(): contagem de registros relacionados sem carregar os dados.
 * - where_has(): filtra resultados que possuem uma relação satisfazendo condições.
 * - where_doesnt_have(): filtra resultados que NÃO possuem uma relação.
 * - where_raw(): cláusula WHERE com SQL bruto (com proteção contra injeção).
 * - eager_load_relations(): resolve e injeta os relacionamentos nos models.
 * - apply_counts(): injeta as contagens nos models via GROUP BY otimizado.
 *
 * Utilizado exclusivamente por {@see \MUCRM\engine\eloquent\builder}.
 *
 * ── Propriedades herdadas de builder ──────────────────────────────────────────
 * @property array  $with        Relações registradas para Eager Loading.
 * @property array  $withCounts  Relações registradas para contagem.
 * @property array  $wheres      Condições WHERE da query.
 * @property array  $bindings    Bindings de parâmetros da query.
 * @property mixed  $db          Conexão PDO ativa.
 * @property string $table       Nome da tabela principal.
 * @property string $modelClass  FQCN do model sendo consultado.
 *
 * ── Métodos herdados de builder / builds_queries ─────────────────────────────
 * @method \MUCRM\engine\eloquent\builder where_exists(\MUCRM\engine\eloquent\builder $sub, string $boolean, bool $not) Adiciona EXISTS.
 * @method \MUCRM\engine\eloquent\builder where_column(string $first, string $second, string $boolean) Compara duas colunas.
 * @method string sanitize_boolean(string $boolean)            Valida e padroniza 'AND'/'OR'.
 * @method string sanitize_identifier(string $value)           Escapa um identificador SQL.
 *
 * ── Métodos herdados de builder ──────────────────────────────────────────────
 * @method \MUCRM\engine\eloquent\model get_model()            Retorna instância do model para introspecção.
 */
trait queries_relationships
{
    /**
     * Define relações para Eager Loading.
     * @param mixed $relations
     * @return \MUCRM\engine\eloquent\builder
     */
    public function with($relations): self
    {
        if (is_string($relations)) {
            $relations = func_get_args();
        }
        $this->with = array_merge($this->with, (array) $relations);

        return $this;
    }

    /**
     * Define relações para Eager Loading com contagem.
     * @param string|array $relations
     * @return \MUCRM\engine\eloquent\builder
     */
    public function with_count(string|array $relations): \MUCRM\engine\eloquent\builder
    {
        $this->withCounts = array_merge($this->withCounts, (array) $relations);

        return $this;
    }

    /**
     * Adiciona uma restrição à query baseada na existência de uma relação.
     *
     * Este método permite filtrar resultados da query principal apenas para aqueles
     * que possuem uma relação específica que satisfaça as condições do callback.
     *
     * @param string $relation Nome do método de relacionamento no model.
     * @param Closure $callback Função de callback para adicionar condições à query da relação.
     * @return \MUCRM\engine\eloquent\builder
     * @throws Exception Se a relação não estiver definida no model.
     */
    public function where_has(string $relation, Closure $callback): \MUCRM\engine\eloquent\builder
    {

        $model = $this->get_model();

        if (!method_exists($model, $relation)) {
            throw new Exception("Relação {$relation} não existe em " . get_class($model));
        }

        $relationInstance = $model->$relation();

        $relatedQuery = $relationInstance->get_relation_query();

        // callback do usuário
        $callback($relatedQuery);

        // vínculo entre tabelas
        $relationInstance->add_exists_constraint($relatedQuery);
        self::strip_order_for_exists($relatedQuery);

        return $this->where_exists($relatedQuery);
    }

    /**
     * Adiciona uma restrição WHERE bruta à query.
     *
     * @param string $sql String SQL com placeholders (?).
     * @param array $bindings Array com os valores para os placeholders.
     * @param string $boolean Operador lógico booleano ('AND' ou 'OR').
     * @return \MUCRM\engine\eloquent\builder
     */
    public function where_raw(string $sql, array $bindings = [], string $boolean = 'AND')
    {
        if (empty($bindings) && (str_contains($sql, '$') || str_contains($sql, "' ."))) {
            throw new Exception(
                "MUCRM Game Framework Security: O método whereRaw não permite variáveis diretas. " .
                "Utilize '?' e passe os valores via array de bindings para evitar SQL Injection."
            );
        }

        $this->wheres[] = [
            'type'    => 'raw',
            'sql'     => $sql,
            'boolean' => $this->sanitize_boolean($boolean),
        ];

        foreach ($bindings as $binding) {
            $this->bindings[] = $binding;
        }

        return $this;
    }

    /**
     * Adiciona uma restrição à query baseada na ausência de uma relação.
     *
     * Este método permite filtrar resultados da query principal apenas para aqueles
     * que NÃO possuem uma relação específica, ou cuja relação não satisfaça
     * as condições do callback.
     *
     * @param string $relation Nome do método de relacionamento no model.
     * @param Closure|null $callback Função de callback opcional para adicionar condições à query da relação.
     * @return \MUCRM\engine\eloquent\builder
     * @throws Exception Se a relação não estiver definida no model.
     */
    public function where_doesnt_have(string $relation, ?Closure $callback = null): \MUCRM\engine\eloquent\builder
    {
        $model = $this->get_model();

        if (!method_exists($model, $relation)) {
            throw new Exception("Relação {$relation} não existe em " . get_class($model));
        }

        $relationInstance = $model->$relation();

        $relatedQuery = $relationInstance->get_relation_query();

        if ($callback) {
            $callback($relatedQuery);
        }

        // vínculo entre tabelas
        $relationInstance->add_exists_constraint($relatedQuery);
        self::strip_order_for_exists($relatedQuery);

        return $this->where_exists($relatedQuery, 'and', true);
    }

    /**
     * EXISTS só pergunta se há linha: o ORDER BY da relação (ex.: comments() com
     * order_by('id')) não serve e o SQL Server recusa ORDER BY em subconsulta sem TOP.
     */
    private static function strip_order_for_exists(\MUCRM\engine\eloquent\builder $query): void
    {
        $query->order  = '';
        $query->limit  = null;
        $query->offset = null;
    }

    /**
     * Executa o Eager Loading das relações informadas em models já carregados.
     *
     * Usado por model::load(), model::load_missing() e collection::load().
     * Equivale a with() aplicado a resultados existentes.
     *
     * @internal
     * @param array $models Models (da mesma classe) que receberão as relações.
     * @param array $relations Ex.: ['orders', 'department.employees' => fn ($q) => ...]
     * @return array Os mesmos models, com as relações definidas.
     */
    public function load_relations(array $models, array $relations): array
    {
        $models = array_values($models);

        if (empty($models) || empty($relations)) {
            return $models;
        }

        $this->with = $relations;

        try {
            return $this->eager_load_relations($models);
        } finally {
            $this->with = [];
        }
    }

    /**
     * Adiciona ao SELECT uma coluna por chave do pai que informa, para cada linha,
     * se ela pertence àquele pai: CASE WHEN coluna = ? THEN 1 ELSE 0 END.
     *
     * O pareamento fica a cargo do banco, então respeita a semântica de comparação
     * de cada driver/coluna (collation case-insensitive, espaços à direita etc.).
     *
     * @internal
     * @param string $column Coluna (qualificada) comparada.
     * @param array $keys Chaves dos pais, na ordem dos índices mucrm_eager_{i}.
     * @return \MUCRM\engine\eloquent\builder
     */
    public function select_eager_matches(string $column, array $keys): \MUCRM\engine\eloquent\builder
    {
        $safe = $this->sanitize_identifier($column);

        foreach (array_values($keys) as $index => $key) {
            $alias                = $this->sanitize_identifier(self::eager_alias($index));
            $this->columns[]      = "CASE WHEN {$safe} = ? THEN 1 ELSE 0 END AS {$alias}";
            $this->selectBindings[] = $key;
        }

        return $this;
    }

    /**
     * Prefixo das colunas de pareamento removidas dos models após o Eager Loading.
     */
    public static function eager_alias(int $index): string
    {
        return "mucrm_eager_{$index}";
    }

    /**
     * Quantas chaves de pais por consulta de Eager Loading/contagem.
     * Mantém o total de parâmetros longe do limite do SQL Server (2100).
     */
    protected function eager_chunk_size(): int
    {
        return 100;
    }

    /**
     * Agrupa as entradas de with() pela relação base.
     *
     * ['items', 'items.proto', 'items.offers' => fn, 'user' => fn] vira:
     *   items → constraint null, nested ['proto' => null, 'offers' => fn]
     *   user  → constraint fn,   nested []
     *
     * Assim cada relação base é consultada UMA vez, e a closure de um caminho
     * aninhado é aplicada no último nível (offers), não no primeiro (items).
     *
     * @return array<string, array{constraint: ?Closure, nested: array<string, ?Closure>}>
     */
    protected function parse_eager_tree(array $relations): array
    {
        $tree = [];

        foreach ($relations as $name => $constraint) {
            if (is_int($name)) {
                $name       = $constraint;
                $constraint = null;
            }

            $name = trim((string) $name);

            if ($name === '') {
                continue;
            }

            $constraint   = $constraint instanceof Closure ? $constraint : null;
            [$base, $rest] = array_pad(explode('.', $name, 2), 2, null);

            $tree[$base] ??= ['constraint' => null, 'nested' => []];

            if ($rest === null || $rest === '') {
                if ($constraint) {
                    $tree[$base]['constraint'] = $constraint;
                }

                continue;
            }

            if ($constraint || !array_key_exists($rest, $tree[$base]['nested'])) {
                $tree[$base]['nested'][$rest] = $constraint;
            }
        }

        return $tree;
    }

    /**
     * Converte o mapa nested (caminho => closure|null) no formato aceito por with().
     */
    protected function nested_eager_list(array $nested): array
    {
        $list = [];

        foreach ($nested as $path => $constraint) {
            if ($constraint) {
                $list[$path] = $constraint;
            } else {
                $list[] = $path;
            }
        }

        return $list;
    }

    /**
     * Resolve e carrega os relacionamentos definidos previamente via `with()`.
     *
     * - Uma consulta por relação base (por bloco de 100 pais), mesmo com vários
     *   caminhos aninhados ('items.proto', 'items.offers').
     * - has_many / belongs_to_many recebem Collection; has_one / belongs_to recebem model|null.
     * - O pareamento pai ↔ relacionado é decidido pelo banco (select_eager_matches()).
     *
     * @param array $models Array de instâncias do model pai.
     * @return array Os modelos atualizados com as relações injetadas em suas instâncias.
     * @throws Exception Se algum relacionamento solicitado não estiver presente no model.
     */
    protected function eager_load_relations(array $models)
    {
        $models = array_values($models);

        if (empty($models)) {
            return $models;
        }

        foreach ($this->parse_eager_tree($this->with) as $name => $node) {
            $anchor = $models[0];

            if (!method_exists($anchor, $name)) {
                throw new Exception("MUCRM Error: Relação [{$name}] não definida.");
            }

            $relation = $anchor->$name();

            if (!$relation instanceof \MUCRM\engine\eloquent\relations\relation) {
                throw new Exception("MUCRM Error: [{$name}] não retorna uma relação.");
            }

            // Polimórfica inversa: uma consulta por tipo de dono.
            if ($relation instanceof \MUCRM\engine\eloquent\relations\morph_to) {
                $relation->eager_load($models, $name, $node['constraint'], $this->nested_eager_list($node['nested']));

                continue;
            }

            $keys    = $relation->get_eager_keys($models);
            $matches = [];

            foreach (array_chunk($keys, $this->eager_chunk_size()) as $chunkIndex => $chunk) {
                // Relação nova por bloco: get() reseta o builder após executar.
                $chunkRelation = $chunkIndex === 0 ? $relation : $anchor->$name();
                $query         = $chunkRelation->get_query();

                $chunkRelation->add_eager_constraints($this->models_with_keys($chunkRelation, $models, $chunk));

                if ($node['constraint']) {
                    ($node['constraint'])($query);
                }

                if (!empty($node['nested'])) {
                    $query->with($this->nested_eager_list($node['nested']));
                }

                $query->select_eager_matches($chunkRelation->get_eager_match_column(), $chunk);

                $this->collect_eager_matches($query->get(), $chunk, $matches);
            }

            $this->assign_eager_matches($models, $name, $relation, $matches);
        }

        return $models;
    }

    /**
     * Models cuja chave está no bloco (comparação exata do PHP).
     */
    protected function models_with_keys($relation, array $models, array $chunk): array
    {
        $wanted = [];

        foreach ($chunk as $key) {
            $wanted[\MUCRM\engine\eloquent\relations\relation::key_tag($key)] = true;
        }

        return array_values(array_filter($models, function ($model) use ($relation, $wanted) {
            $key = $relation->get_eager_parent_key($model);

            return $key !== null && $key !== '' && isset($wanted[\MUCRM\engine\eloquent\relations\relation::key_tag($key)]);
        }));
    }

    /**
     * Lê as colunas de pareamento de cada registro relacionado e as remove do model.
     *
     * @param iterable $related Registros retornados pela consulta do bloco.
     * @param array $chunk Chaves do bloco (índice i ↔ mucrm_eager_i).
     * @param array $matches Acumulador: key_tag => [registros...]
     */
    protected function collect_eager_matches(iterable $related, array $chunk, array &$matches): void
    {
        foreach ($related as $record) {
            $attributes = $record instanceof \MUCRM\engine\eloquent\model
                ? $record->get_attributes()
                : (array) $record;

            foreach ($chunk as $index => $key) {
                if ((int) ($attributes[self::eager_alias($index)] ?? 0) === 1) {
                    $matches[\MUCRM\engine\eloquent\relations\relation::key_tag($key)][] = $record;
                }
            }

            if ($record instanceof \MUCRM\engine\eloquent\model) {
                $record->strip_eager_attributes();
            }
        }
    }

    /**
     * Define a relação em cada pai: Collection para "muitos", model|null para "um".
     */
    protected function assign_eager_matches(array $models, string $name, $relation, array $matches): void
    {
        $many = $relation->is_eager_many();

        foreach ($models as $model) {
            $key   = $relation->get_eager_parent_key($model);
            $found = ($key === null || $key === '')
                ? []
                : ($matches[\MUCRM\engine\eloquent\relations\relation::key_tag($key)] ?? []);

            $model->set_relation(
                $name,
                $many ? new \MUCRM\engine\eloquent\relations\collection($found) : ($found[0] ?? null)
            );
        }
    }

    /**
     * Aplica contagens de relacionamentos nos resultados.
     *
     * Para cada relação registrada no with_count(), uma única consulta (por bloco
     * de 100 pais) devolve SUM(CASE WHEN coluna = ? THEN 1 ELSE 0 END) por pai.
     * Funciona para has_many, has_one, belongs_to e belongs_to_many (conta na pivô)
     * e respeita a semântica de comparação do banco.
     *
     * Resultado: cada model recebe a propriedade {relacao}_count.
     * Exemplo: $post->comments_count = 15
     *
     * @param array $models Lista de models já hidratados.
     * @return array Os mesmos models com as contagens injetadas.
     */
    protected function apply_counts(array $models): array
    {
        if (empty($models)) {
            return $models;
        }

        foreach ($this->withCounts as $relationName) {
            $firstModel = $models[0];

            // Verifica se o model possui o método da relação
            if (!method_exists($firstModel, $relationName)) {
                continue;
            }

            $relation = $firstModel->$relationName();

            if (!$relation instanceof \MUCRM\engine\eloquent\relations\relation) {
                continue;
            }

            if ($relation instanceof \MUCRM\engine\eloquent\relations\morph_to) {
                throw new \LogicException("with_count('{$relationName}') não funciona em morph_to: o dono pode estar em qualquer tabela.");
            }

            $column = $relation->get_eager_match_column();
            $table  = $relation->get_count_table();
            $keys   = $relation->get_eager_keys($models);
            $counts = [];

            try {
                foreach (array_chunk($keys, $this->eager_chunk_size()) as $chunkIndex => $chunk) {
                    // A consulta da própria relação: conta com os escopos globais, o soft
                    // delete e as condições fixas dela (tipo da polimórfica, junções).
                    // Relação nova por bloco: get() limpa a consulta (e as junções).
                    $chunkRelation = $chunkIndex === 0 ? $relation : $firstModel->$relationName();
                    $query         = $chunkRelation->get_relation_query();

                    // Só o agregado no SELECT.
                    $query->columns        = ['*'];
                    $query->selectBindings = [];
                    $query->order          = '';
                    $query->limit          = null;
                    $query->offset         = null;
                    $query->with           = [];
                    $query->withCounts     = [];

                    $safe  = $this->sanitize_identifier($column);
                    $sums  = [];

                    foreach ($chunk as $index => $key) {
                        $sums[] = "SUM(CASE WHEN {$safe} = ? THEN 1 ELSE 0 END) AS " . $this->sanitize_identifier("mucrm_count_{$index}");
                    }

                    // Agregação sem GROUP BY: sempre uma linha (dispensa TOP/LIMIT).
                    $row = $query->select_raw(implode(', ', $sums), $chunk)->where_in($column, $chunk)->get()->first();
                    $row = $row instanceof \MUCRM\engine\eloquent\model ? $row->get_attributes() : (array) $row;

                    foreach ($chunk as $index => $key) {
                        $counts[\MUCRM\engine\eloquent\relations\relation::key_tag($key)] = (int) ($row["mucrm_count_{$index}"] ?? 0);
                    }
                }
            } catch (\Throwable $e) {
                \MUCRM\engine\support\log::error('builder@applyCounts falhou', [
                    'relation' => $relationName,
                    'table'    => $table,
                    'message'  => $e->getMessage(),
                ]);

                // Em caso de erro, seta 0 para não quebrar a view
                $counts = [];
            }

            foreach ($models as $model) {
                $key = $relation->get_eager_parent_key($model);

                $model->{"{$relationName}_count"} = ($key === null || $key === '')
                    ? 0
                    : ($counts[\MUCRM\engine\eloquent\relations\relation::key_tag($key)] ?? 0);
            }
        }

        return $models;
    }
}
