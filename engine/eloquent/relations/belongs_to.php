<?php

namespace MUCRM\engine\eloquent\relations;

use MUCRM\engine\eloquent\{builder, model};

/**
 * Representa uma relação de banco de dados do tipo "pertence a" (inverso de has_one / has_many).
 * Exemplo prático: Um Comentário pertence a um Post (Comment belongs to a Post).
 */
class belongs_to extends relation
{
    /**
     * Construtor da relação belongs_to.
     *
     * Invoca o construtor da classe base e tenta aplicar restrições na query
     * se a chave estrangeira do model filho já estiver definida.
     *
     * @param builder $query Construtor de query do model pai.
     * @param model $parent model filho que possui a FK.
     * @param string $foreignKey Chave estrangeira presente na tabela atual (filha).
     * @param string $localKey Chave primária do model proprietário (pai).
     */
    public function __construct(builder $query, model $parent, string $foreignKey, string $localKey)
    {
        parent::__construct($query, $parent, $foreignKey, $localKey);

        // Se o valor existir (não for null), ele aplica o filtro.
        if ($this->parent->get_attribute($this->foreignKey) !== null) {
            $this->add_constraints();
        } else {
            // FK nula: nenhum registro. Sem isso a consulta ficava sem WHERE e
            // devolvia o primeiro registro qualquer da tabela.
            $this->constrain_to_nothing();
        }
    }

    /**
     * Retorna a chave estrangeira qualificada com o nome da tabela filha atual.
     *
     * @return string Exemplo: 'comments.post_id'
     */
    public function get_qualified_foreign_key_name(): string
    {
        return $this->parent->get_table() . '.' . $this->foreignKey;
    }

    /**
     * Retorna a chave local do proprietário qualificada com a tabela pai de destino.
     *
     * @return string Exemplo: 'posts.id'
     */
    public function get_qualified_owner_key_name(): string
    {
        return $this->query->get_table() . '.' . $this->localKey;
    }

    /**
     * Define as restrições essenciais para carregar a relação sob demanda.
     *
     * Aplica uma cláusula WHERE na query relacionada de forma que busque o model
     * cuja chave local coincida com o valor da chave estrangeira atual. Se a FK for
     * nula, força a query a não retornar resultados.
     */
    public function add_constraints(): void
    {
        $foreignKeyValue = $this->parent->get_attribute($this->foreignKey);

        if ($foreignKeyValue !== null) {
            $this->query->where($this->localKey, '=', $foreignKeyValue);
        } else {
            $this->constrain_to_nothing();
        }
    }

    /**
     * Define as restrições para carregar eficientemente a relação (Eager Loading).
     *
     * Captura todas as chaves estrangeiras únicas dos models carregados e utiliza
     * um WHERE IN na consulta relacionada.
     *
     * @param array<int, model> $models Models filhos aos quais injetaremos o pai.
     */
    public function add_eager_constraints(array $models): void
    {
        $keys = $this->get_eager_keys($models);

        if (empty($keys)) {
            $this->constrain_to_nothing();

            return;
        }

        $this->query->where_in($this->get_eager_match_column(), $keys);
    }

    /**
     * Chave do model relacionado (tabela.chave_local).
     */
    public function get_eager_match_column(): string
    {
        return $this->query->get_table() . '.' . $this->localKey;
    }

    /**
     * Valor da chave estrangeira no model que declara a relação.
     */
    public function get_eager_parent_key(model $model): mixed
    {
        return $this->raw_attribute($model, $this->foreignKey);
    }

    /**
     * Obtém a instância do model pai associado a esta relação.
     *
     * Retorna apenas o primeiro registro correspondente, pois a relação de
     * pertence a (belongs_to) aponta invariavelmente para no máximo uma entidade.
     *
     * @return model|null A instância do model pai ou null se não encontrada.
     */
    public function get()
    {
        return $this->query->first();
    }

    /**
     * Cria e vincula simultaneamente um novo registro pai.
     *
     * Persiste o model relacionado via model::create() para garantir que todo o
     * ciclo de vida (boot de traits, eventos creating/created, UUID, etc.) seja
     * executado corretamente. Em seguida atualiza a FK do model atual.
     *
     * @param array $attributes Atributos para o novo model relacionado.
     * @return model O novo model relacionado criado.
     */
    public function create(array $attributes)
    {
        $modelClass   = $this->query->get_model_class();
        $relatedModel = $modelClass::create($attributes);
        $relatedId    = $relatedModel->{$this->localKey};

        $fk = str_contains($this->foreignKey, '.')
            ? explode('.', $this->foreignKey)[1]
            : $this->foreignKey;

        $this->parent->{$fk} = $relatedId;
        $this->parent->save();

        return $relatedModel;
    }

    /**
     * Aplica uma atualização em lote aos models relacionados alvo.
     *
     * @param array $attributes Dados a atualizar no model relacionado.
     * @return bool True em sucesso, false em falha.
     */
    public function update(array $attributes)
    {
        return $this->query->update($attributes);
    }

    /**
     * Desassocia o model relacionado anulando a chave estrangeira local, e então o exclui.
     *
     * Salva o model atual com a FK nula antes de tentar deletar o alvo.
     *
     * @return bool True em sucesso, false em falha na deleção.
     */
    public function delete()
    {
        $fk = str_contains($this->foreignKey, '.')
            ? explode('.', $this->foreignKey)[1]
            : $this->foreignKey;

        $this->parent->{$fk} = null;
        $this->parent->save();

        return $this->query->destroy();
    }
}
