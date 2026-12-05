<?php

namespace MUCRM\engine\eloquent\relations;

use MUCRM\engine\eloquent\{builder, model};

/**
 * class has_many
 *
 * Representa uma relação de banco de dados do tipo "um para muitos".
 * Exemplo prático: Um Post tem muitos Comentários (Post has many Comments).
 */
class has_many extends relation
{
    /**
     * Construtor da relação has_many.
     *
     * Invoca o construtor da relação base e imediatamente tenta aplicar as
     * constraints se o model pai já possuir a chave local preenchida.
     *
     * @param builder $query Construtor de query do model relacionado.
     * @param model $parent model que atua como pai na relação.
     * @param string $foreignKey Chave estrangeira na tabela filha.
     * @param string $localKey Chave primária/local no model pai.
     */
    public function __construct(builder $query, model $parent, string $foreignKey, string $localKey)
    {
        parent::__construct($query, $parent, $foreignKey, $localKey);

        if ($this->parent->get_attribute($this->localKey) !== null) {
            $this->add_constraints();
        } else {
            // Pai sem chave (ex.: model novo): nenhum registro. Sem isso a consulta
            // ficava sem WHERE e devolvia a tabela inteira.
            $this->constrain_to_nothing();
        }
    }

    /**
     * Retorna o nome da chave estrangeira qualificada com a tabela filha.
     *
     * @return string Exemplo: 'comments.post_id'
     */
    public function get_qualified_foreign_key_name(): string
    {
        return $this->query->get_table() . '.' . $this->foreignKey;
    }

    /**
     * Retorna o nome da chave do proprietário (local) qualificada com a tabela pai.
     *
     * @return string Exemplo: 'posts.id'
     */
    public function get_qualified_owner_key_name(): string
    {
        return $this->parent->get_table() . '.' . $this->localKey;
    }

    /**
     * Define a restrição WHERE principal para a relação.
     *
     * Restringe os resultados da query para que retornem apenas os registros
     * filhos onde a FK corresponde ao valor da chave local do pai atual.
     * Caso o pai não possua o valor (ex: model recém instanciado sem dados),
     * aplica uma cláusula que forçará o retorno vazio.
     */
    public function add_constraints(): void
    {
        $value = $this->parent->{$this->localKey} ?? null;

        if ($value !== null) {
            $this->query->where($this->foreignKey, '=', $value);
        } else {
            $this->constrain_to_nothing();
        }
    }

    /**
     * Define a condição WHERE IN para resolver o problema N+1 via Eager Loading.
     *
     * Extrai todas as chaves locais dos models pais fornecidos e adiciona uma
     * única cláusula WHERE IN na query relacionada.
     *
     * @param array<int, model> $models Array de instâncias do model pai.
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
     * Chave estrangeira na tabela relacionada (tabela.chave_estrangeira).
     */
    public function get_eager_match_column(): string
    {
        return $this->query->get_table() . '.' . $this->foreignKey;
    }

    /**
     * Valor da chave local do model pai.
     */
    public function get_eager_parent_key(model $model): mixed
    {
        return $this->raw_attribute($model, $this->localKey);
    }

    /**
     * Sempre true: a relação devolve uma collection.
     */
    public function is_eager_many(): bool
    {
        return true;
    }

    /**
     * Executa a query da relação e retorna os registros encontrados.
     *
     * @return array<int, model> Retorna um array contendo as instâncias filhas relacionadas.
     */
    public function get()
    {
        return $this->query->get();
    }

    /**
     * Cria um novo registro relacionado, auto-preenchendo a chave estrangeira.
     *
     * O model filho será criado via model::create() para garantir que todo o
     * ciclo de vida (boot de traits, eventos creating/created, UUID, etc.) seja
     * executado corretamente.
     *
     * @param array $attributes Atributos para o novo registro filho.
     * @return model A instância recém-criada e persistida.
     */
    public function create(array $attributes)
    {
        $attributes[$this->foreignKey] = $this->parent->{$this->localKey};

        $modelClass = $this->query->get_model_class();

        return $modelClass::create($attributes);
    }

    /**
     * Atualiza os registros do relacionamento em lote.
     *
     * Exemplo: `$post->comments()->update(['active' => 0]);`
     *
     * @param array $attributes Atributos e valores que devem ser atualizados.
     * @return bool True em caso de sucesso na atualização, false caso contrário.
     */
    public function update(array $attributes)
    {
        return $this->query->update($attributes);
    }

    /**
     * Exclui em lote todos os registros atrelados a este relacionamento.
     *
     * Exemplo: `$post->comments()->delete();`
     *
     * @return bool True em caso de sucesso na exclusão, false caso contrário.
     */
    public function delete()
    {
        return $this->query->destroy();
    }
}
