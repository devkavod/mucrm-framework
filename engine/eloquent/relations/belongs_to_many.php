<?php

namespace MUCRM\engine\eloquent\relations;

use MUCRM\engine\eloquent\{builder, model};

/**
 * class belongs_to_many
 *
 * Representa uma relação de banco de dados "muitos para muitos" através de uma tabela pivô.
 * Exemplo prático: Uma Categoria pertence a muitos Posts e vice-versa (ManyToMany).
 *
 * @package App\mucrm\engine\eloquent\relations
 */
class belongs_to_many extends relation
{
    /**
     * O nome da tabela intermediária / pivô.
     *
     * @var string
     */
    protected string $pivotTable;

    /**
     * O nome da coluna na tabela pivô referente ao model de origem (pai).
     *
     * @var string
     */
    protected string $foreignPivotKey;

    /**
     * O nome da coluna na tabela pivô referente ao model de destino (relacionado).
     *
     * @var string
     */
    protected string $relatedPivotKey;

    /**
     * O nome da chave primária no model relacionado.
     *
     * @var string
     */
    protected string $relatedKey;

    /**
     * Indica se o JOIN com a pivô já foi aplicado à query.
     *
     * @var bool
     */
    protected bool $pivotJoined = false;

    /**
     * Construtor da relação muitos para muitos.
     *
     * Inicializa as propriedades de configuração da tabela pivô e invoca o
     * parent construct.
     *
     * @param builder $query Instância do builder da tabela alvo (relacionada).
     * @param model $parent Instância do model de origem (pai) que define a relação.
     * @param string $table Nome da tabela pivô (intermediária).
     * @param string $foreignPivotKey Coluna de chave estrangeira do model pai na tabela pivô.
     * @param string $relatedPivotKey Coluna de chave estrangeira do model relacionado na tabela pivô.
     * @param string $localKey Coluna de chave primária do model pai.
     * @param string $relatedKey Coluna de chave primária do model alvo.
     */
    public function __construct(builder $query, model $parent, string $table, string $foreignPivotKey, string $relatedPivotKey, string $localKey, string $relatedKey)
    {
        $this->pivotTable      = $table;
        $this->foreignPivotKey = $foreignPivotKey;
        $this->relatedPivotKey = $relatedPivotKey;
        $this->relatedKey      = $relatedKey;

        // Repassamos para a relation base
        parent::__construct($query, $parent, $relatedPivotKey, $localKey);

        // JOIN com a pivô uma única vez (lazy, eager, where_has e with_count reutilizam).
        // Seleciona só as colunas do model relacionado: com SELECT * o "id" da pivô
        // sobrescreveria o "id" do registro relacionado.
        $this->ensure_pivot_join();

        // O SEGREDO: Verificamos se o pai tem a LOCAL KEY (ex: id ou memb___id)
        // Se tentarmos acessar a foreignPivotKey no pai, daria erro de Lazy Loading.
        if (isset($this->parent->{$this->localKey})) {
            $this->add_constraints();
        } else {
            $this->constrain_to_nothing();
        }
    }

    /**
     * Garante o INNER JOIN com a tabela pivô (sem duplicar) e o SELECT da tabela relacionada.
     */
    protected function ensure_pivot_join(): void
    {
        if ($this->pivotJoined) {
            return;
        }

        $table = $this->query->get_table();

        $this->query->join(
            $this->pivotTable,
            "{$table}.{$this->relatedKey}",
            "=",
            "{$this->pivotTable}.{$this->relatedPivotKey}"
        );

        if ($this->query->get_columns() === ['*']) {
            $this->query->select("{$table}.*");
        }

        $this->pivotJoined = true;
    }

    /**
     * Retorna a chave estrangeira de origem qualificada pela tabela pivô.
     *
     * @return string O nome da chave qualificada (ex: 'post_tag.post_id').
     */
    public function get_qualified_foreign_key_name(): string
    {
        return $this->pivotTable . '.' . $this->foreignPivotKey;
    }

    /**
     * Retorna a chave local do model pai qualificada.
     *
     * Usada pelo where_has()/where_doesnt_have(): a subquery (relacionado JOIN pivô)
     * é correlacionada por pivô.foreignPivotKey = pai.localKey.
     * (Antes retornava relacionado.relatedKey, o que comparava a pivô com ela mesma.)
     *
     * @return string O nome da chave qualificada (ex: 'posts.id').
     */
    public function get_qualified_owner_key_name(): string
    {
        return $this->parent->get_table() . '.' . $this->localKey;
    }

    /**
     * Define a restrição e vinculação SQL principal para navegação direta no relacionamento.
     *
     * Executa o INNER JOIN dinâmico utilizando a tabela pivô declarada e limita as
     * linhas onde a pivot key associada corresponde ao id primário do model pai atual.
     *
     * @return void
     */
    public function add_constraints(): void
    {
        // JOIN entre a tabela de destino e a pivô (aplicado uma única vez)
        $this->ensure_pivot_join();

        $parentKey = $this->parent->{$this->localKey} ?? null;

        if ($parentKey !== null) {
            $this->query->where("{$this->pivotTable}.{$this->foreignPivotKey}", '=', $parentKey);
        } else {
            $this->constrain_to_nothing();
        }
    }

    /**
     * Efetiva restrições avançadas direcionadas unicamente para Eager Loading.
     *
     * Reaproveita o JOIN já aplicado e, ao invés de atrelar a um único parent ID,
     * efetua um WHERE IN contra a coluna da pivô. O pareamento com cada pai é feito
     * pelo próprio banco (ver builder::select_eager_matches()).
     *
     * @param array<int, model> $models Instâncias carregadas do model originário.
     * @return void
     */
    public function add_eager_constraints(array $models): void
    {
        $this->ensure_pivot_join();

        $keys = $this->get_eager_keys($models);

        if (empty($keys)) {
            $this->constrain_to_nothing();

            return;
        }

        $this->query->where_in($this->get_eager_match_column(), $keys);
    }

    public function get_eager_match_column(): string
    {
        return "{$this->pivotTable}.{$this->foreignPivotKey}";
    }

    public function get_eager_parent_key(model $model): mixed
    {
        return $this->raw_attribute($model, $this->localKey);
    }

    public function is_eager_many(): bool
    {
        return true;
    }

    /**
     * with_count() conta os vínculos na tabela pivô.
     */
    public function get_count_table(): string
    {
        return $this->pivotTable;
    }

    /**
     * Avalia e executa a query final deste builder atrelado, trazendo todos os modelos válidos.
     *
     * @return array<int, model> Coleção/Array de dados da tabela alvo materializados em Models.
     */
    public function get()
    {
        return $this->query->get();
    }

    /**
     * Gera e devolve um raw query builder direcionado exclusivamente à Tabela Pivô.
     *
     * O model class da pivot baseia-se na classe root, alterando no voo sua tabela.
     *
     * @return builder
     */
    protected function new_pivot_query()
    {
        $parentClass = get_class($this->parent);

        return $parentClass::query()->table($this->pivotTable);
    }

    /**
     * Associa um ou múltiplos IDs vinculando a entidade parente à(s) entidade(s) alvo.
     *
     * Efetiva `INSERT`s paralelos na tabela pivô intermediária sem destruir ou remover
     * ligações preexistentes.
     *
     * @param mixed $id Um inteiro representativo de um ID alvo, ou array de IDs.
     * @param array $attributes Opcionalmente injeções nativas para features extra-colunas na pivot table.
     * @return void
     */
    public function attach($id, array $attributes = []): void
    {
        $parentId = $this->parent->{$this->localKey};
        $ids      = is_array($id) ? $id : [$id];

        foreach ($ids as $relatedId) {
            $record = array_merge($attributes, [
                $this->foreignPivotKey => $parentId,
                $this->relatedPivotKey => $relatedId,
            ]);

            $this->new_pivot_query()->insert($record);
        }
    }

    /**
     * Desassocia um ou múltiplos IDs soltando ligações da tabela pivô.
     *
     * Caso nenhum array de IDs seja informado, funcionará como um clear global
     * destruindo toda ligação da pivot table conectada apenas por esse $parentId.
     *
     * @param mixed|null $ids IDs de remoção explícita ou null para hard clear.
     * @return bool Confirmará execução concluída ou falha do delete statement.
     */
    public function detach($ids = null): bool
    {
        $parentId = $this->parent->{$this->localKey};
        $query    = $this->new_pivot_query()->where($this->foreignPivotKey, $parentId);

        if (!is_null($ids)) {
            $ids = is_array($ids) ? $ids : (array) $ids;
            $query->where_in($this->relatedPivotKey, $ids);
        }

        return $query->destroy();
    }

    /**
     * Sincroniza um array definido de IDs à entidade pai.
     *
     * A natureza do Sync garante que a listagem passe a ser exata após a execução,
     * apagando as chaves não informadas e adicionando chaves virgens.
     *
     * @param array $ids Listagem array definitiva dos elementos vinculados à entidade pai.
     * @return array Mapa gerado devolvendo 'attached' (inseridas) e 'detached' (removidas).
     */
    public function sync(array $ids): array
    {
        $parentId = $this->parent->{$this->localKey};

        $currentIds = $this->current_pivot_ids(
            $this->new_pivot_query()
                ->select($this->relatedPivotKey)
                ->where($this->foreignPivotKey, $parentId)
                ->get()
        );

        $detachIds = array_diff($currentIds, $ids);
        $attachIds = array_diff($ids, $currentIds);

        if (!empty($detachIds)) {
            $this->detach($detachIds);
        }

        if (!empty($attachIds)) {
            $this->attach($attachIds);
        }

        return ['attached' => array_values($attachIds), 'detached' => array_values($detachIds)];
    }

    /**
     * Alterna (Toggle) a presença de ligações na pivô usando inteligência lógica de inversão.
     *
     * Desassocia caso a respectiva linha de ponte exista, ou associa / anexa em
     * caso de ausência completa na base.
     *
     * @param array $ids IDs para checagem e inversão paralela de status pivô.
     * @return array Status array relatando o que foi desanexado e anexado após toggle.
     */
    public function toggle(array $ids): array
    {
        $parentId = $this->parent->{$this->localKey};

        $currentIds = $this->current_pivot_ids(
            $this->new_pivot_query()
                ->select($this->relatedPivotKey)
                ->where($this->foreignPivotKey, $parentId)
                ->where_in($this->relatedPivotKey, $ids)
                ->get()
        );

        $detachIds = $currentIds;
        $attachIds = array_diff($ids, $currentIds);

        if (!empty($detachIds)) {
            $this->detach($detachIds);
        }

        if (!empty($attachIds)) {
            $this->attach($attachIds);
        }

        return ['attached' => array_values($attachIds), 'detached' => array_values($detachIds)];
    }

    /**
     * IDs relacionados das linhas da pivô.
     *
     * get() devolve uma collection (ArrayObject) — array_map() nela lançava TypeError.
     * Lê o atributo bruto para não confundir a coluna com um método do model pai.
     *
     * @param iterable $records
     * @return array
     */
    protected function current_pivot_ids(iterable $records): array
    {
        $ids = [];

        foreach ($records as $record) {
            $ids[] = $record instanceof model
                ? ($record->get_attributes()[$this->relatedPivotKey] ?? null)
                : ($record->{$this->relatedPivotKey} ?? null);
        }

        return $ids;
    }
}
