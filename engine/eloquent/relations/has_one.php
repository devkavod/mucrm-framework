<?php

namespace MUCRM\engine\eloquent\relations;

use MUCRM\engine\eloquent\{builder, model};

/**
 * class has_one
 *
 * Representa uma relação de banco de dados do tipo "um para um" estrito.
 * Exemplo prático: Um Usuário tem um Perfil (User has one Profile).
 */
class has_one extends relation
{
    /**
     * Construtor da relação has_one.
     *
     * O construtor chama o construtor pai e aplica dinamicamente restrições (constraints)
     * caso o model principal já tenha o valor de sua chave primária carregado.
     *
     * @param builder $query Construtor do model relacionado.
     * @param model $parent A instância pai no qual a relação foi definida.
     * @param string $foreignKey O nome da chave estrangeira na tabela relacionada.
     * @param string $localKey O nome da chave local na tabela principal (pai).
     */
    public function __construct(builder $query, model $parent, string $foreignKey, string $localKey)
    {
        parent::__construct($query, $parent, $foreignKey, $localKey);

        // Usamos get_attribute para evitar disparar o Lazy Loading de forma errada
        // e verificamos se o valor existe antes de rodar o add_constraints.
        if ($this->parent->get_attribute($this->localKey) !== null) {
            $this->add_constraints();
        } else {
            // Pai sem chave: nenhum registro. (O antigo where(fk, '=', '0') casava linhas com FK '0'.)
            $this->constrain_to_nothing();
        }
    }

    /**
     * Retorna a chave do proprietário devidamente qualificada.
     *
     * @return string O nome da chave local associado à tabela pai.
     */
    public function get_qualified_owner_key_name(): string
    {
        return $this->parent->get_table() . '.' . $this->localKey;
    }

    /**
     * Retorna a chave estrangeira relacionada devidamente qualificada.
     *
     * @return string O nome da chave estrangeira associada à tabela relacionada.
     */
    public function get_qualified_foreign_key_name(): string
    {
        return $this->query->get_table() . '.' . $this->foreignKey;
    }

    /**
     * Aplica a condição de busca padrão da relação (acesso direto lazy loading).
     *
     * Filtra a query base no valor da chave local definida para este relacionamento.
     */
    public function add_constraints(): void
    {
        $value = $this->parent->get_attribute($this->localKey);

        if ($value !== null) {
            $this->query->where($this->foreignKey, '=', $value);
        }
    }

    /**
     * Consolida as buscas ao aplicar as restrições de Eager Loading.
     *
     * Processa múltiplos parent models simultaneamente e extrai suas chaves
     * locais para performar uma única consulta via cláusula IN.
     *
     * @param array<int, model> $models Instâncias originais em lista.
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
     * Dispara a query relacionada para obter o resultado final como single model.
     *
     * Retorna invariavelmente apenas uma unidade, compatível com a natureza "um para um".
     *
     * @return model|null Retorna a instância associada ou nulo.
     */
    public function get()
    {
        return $this->query->first();
    }

    /**
     * Inserção orientada a relacionamento.
     *
     * Instancia um novo model relacionado via model::create() para garantir que
     * todo o ciclo de vida (boot de traits, eventos creating/created, UUID, etc.)
     * seja executado corretamente.
     *
     * @param array $attributes O dicionário associativo a ser persistido.
     * @return model A recém formada instância originada pelo model.
     */
    public function create(array $attributes)
    {
        $attributes[$this->foreignKey] = $this->parent->get_attribute($this->localKey);

        $modelClass = $this->query->get_model_class();

        return $modelClass::create($attributes);
    }

    /**
     * Atualização delegada ao relacionamento configurado.
     *
     * @param array $attributes Dicionário chave-valor com os campos mutáveis.
     * @return bool Confirmará verdadeiro se executada satisfatoriamente.
     */
    public function update(array $attributes)
    {
        return $this->query->update($attributes);
    }

    /**
     * Destrói programaticamente o target atual associado ao model pai.
     *
     * @return bool Refletirá sucesso (true) na exclusão.
     */
    public function delete()
    {
        return $this->query->destroy();
    }
}
