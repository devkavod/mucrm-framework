<?php

namespace MUCRM\engine\eloquent\relations;

use MUCRM\engine\eloquent\{builder, model};

/**
 * Classe base abstrata para todas as relações do ORM.
 * Define a interface e o comportamento comum para todas as relações do Eloquent
 * (has_one, has_many, belongs_to e belongs_to_many). Esta classe atua como um proxy
 * para o Query builder subjacente.
 */
abstract class relation
{
    /**
     * Instância do builder para a tabela relacionada.
     */
    protected builder $query;

    /**
     * model pai que contém a relação.
     */
    protected model $parent;

    /**
     * Nome da coluna de chave estrangeira.
     */
    protected string $foreignKey;

    /**
     * Nome da coluna de chave local.
     */
    protected string $localKey;

    /**
     * Construtor da relação base.
     *
     * @param builder $query Instância do Query builder da tabela relacionada.
     * @param model $parent Instância do model pai da relação.
     * @param string $foreignKey Nome da coluna de chave estrangeira.
     * @param string $localKey Nome da coluna de chave local.
     */
    public function __construct(builder $query, model $parent, string $foreignKey, string $localKey)
    {
        $this->query      = $query;
        $this->parent     = $parent;
        $this->foreignKey = $foreignKey;
        $this->localKey   = $localKey;
    }

    /**
     * Retorna o nome completo da chave estrangeira com o qualificador da tabela.
     *
     * @return string O nome qualificado (ex: 'posts.user_id').
     */
    abstract public function get_qualified_foreign_key_name(): string;

    /**
     * Retorna o nome completo da chave do proprietário com o qualificador da tabela.
     *
     * @return string O nome qualificado (ex: 'users.id').
     */
    abstract public function get_qualified_owner_key_name(): string;

    /**
     * Delega dinamicamente chamadas de métodos inexistentes para o builder da relação.
     *
     * Permite encadear métodos do Query builder diretamente a partir da relação:
     * Ex: $this->has_many(...)->select(...)->where(...)->get()
     *
     * @param string $method Nome do método chamado.
     * @param array $parameters Argumentos passados para o método.
     * @return mixed A própria instância da relação ou o resultado do builder.
     */
    public function __call($method, $parameters)
    {
        $result = call_user_func_array([$this->query, $method], $parameters);

        if ($result === $this->query) {
            return $this;
        }

        return $result;
    }

    /**
     * Obtém o nome da coluna definida como chave estrangeira.
     *
     * @return string
     */
    public function get_foreign_key(): string
    {
        return $this->foreignKey;
    }

    /**
     * Obtém o nome da coluna definida como chave local.
     *
     * @return string
     */
    public function get_local_key(): string
    {
        return $this->localKey;
    }

    /**
     * Aplica as condições (constraints) WHERE essenciais para acesso direto ($model->relacao).
     *
     * Este método deve injetar as regras na query de modo que ela busque apenas
     * os registros que pertençam à instância pai atual.
     */
    abstract public function add_constraints(): void;

    /**
     * Aplica as condições WHERE IN necessárias para o Eager Loading (uso do with).
     *
     * @param array $models Lista de instâncias de models pais (para buscar as FKs em lote).
     */
    abstract public function add_eager_constraints(array $models): void;

    // ─── Eager loading / contagem ────────────────────────────────────────────

    /**
     * Coluna (qualificada) da query relacionada comparada com a chave do pai
     * no Eager Loading e no with_count(). A comparação é feita pelo banco, então
     * respeita collation e espaços à direita de cada driver.
     */
    abstract public function get_eager_match_column(): string;

    /**
     * Valor do model pai usado para o pareamento (lido direto dos atributos,
     * sem disparar lazy loading).
     */
    abstract public function get_eager_parent_key(model $model): mixed;

    /**
     * true quando a relação devolve vários registros (Collection).
     */
    public function is_eager_many(): bool
    {
        return false;
    }

    /**
     * Tabela onde o with_count() conta os registros relacionados.
     */
    public function get_count_table(): string
    {
        return $this->query->get_table();
    }

    /**
     * Chaves distintas (comparação exata do PHP) dos pais informados.
     * Valores null e '' são ignorados — não apontam para nenhum registro.
     *
     * @param array<int, model> $models
     * @return array<int, mixed>
     */
    public function get_eager_keys(array $models): array
    {
        $keys = [];

        foreach ($models as $model) {
            $key = $this->get_eager_parent_key($model);

            if ($key === null || $key === '') {
                continue;
            }

            $keys[self::key_tag($key)] = $key;
        }

        return array_values($keys);
    }

    /**
     * Identificador exato de uma chave (tipo + valor) para indexação em PHP.
     */
    public static function key_tag(mixed $key): string
    {
        return (is_int($key) ? 'i:' : 's:') . (string) $key;
    }

    /**
     * Lê um atributo bruto do model (aceita "tabela.coluna").
     */
    protected function raw_attribute(model $model, string $key): mixed
    {
        if (str_contains($key, '.')) {
            $key = substr($key, strrpos($key, '.') + 1);
        }

        return $model->get_attributes()[$key] ?? null;
    }

    /**
     * Restrição que não retorna nenhum registro (pai sem chave).
     * Usa SQL bruto: where('1', '=', '0') geraria a coluna inexistente [1].
     */
    protected function constrain_to_nothing(): void
    {
        $this->query->where_raw('1 = 0');
    }

    /**
     * Retorna a instância do Query builder interno desta relação.
     *
     * Pode ser utilizado para manipulação direta da query SQL em montagem.
     *
     * @return builder
     */
    public function get_query(): builder
    {
        $this->query->reset_wheres();

        return $this->query;
    }

    /**
     * Consulta do relacionado com as condições fixas da relação, sem o vínculo
     * com um pai: o tipo da polimórfica, o soft delete da tabela do meio. Base do
     * where_has(), where_doesnt_have() e with_count().
     */
    public function get_relation_query(): builder
    {
        return $this->get_query();
    }

    /**
     * Liga a consulta do relacionado ao pai no where_has() / where_doesnt_have():
     * chave do pai = chave estrangeira. A polimórfica troca (compara como texto).
     */
    public function add_exists_constraint(builder $query): void
    {
        $query->where_column($this->get_qualified_owner_key_name(), $this->get_qualified_foreign_key_name());
    }

    /**
     * Executa o drop em cascata diretamente nos registros carregados desta relação.
     *
     * @param string|null $childRelation Nome da relação filha para efeito dominó (opcional).
     */
    public function drop(?string $childRelation = null): void
    {
        // Executa a query da relação (o get() vai trazer a nossa Collection)
        $collection = $this->get();

        // Se trouxe registros, roda o drop() da própria Collection neles!
        if ($collection && method_exists($collection, 'drop')) {
            $collection->drop($childRelation);
        }
    }
}
