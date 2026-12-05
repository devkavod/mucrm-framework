<?php

namespace MUCRM\engine\eloquent\concerns;

use MUCRM\engine\eloquent\relations\{belongs_to, belongs_to_many, collection, has_many, has_one};

/**
 * Trait has_relationships
 *
 * Define e gerencia os relacionamentos do Eloquent (has_one, has_many, belongs_to, belongs_to_many),
 * incluindo o carregamento dinâmico (lazy loading) e o gerenciamento do estado das relações carregadas.
 */
trait has_relationships
{
    /**
     * Define uma relação "um para muitos".
     *
     * @param string $related Classe do model relacionado.
     * @param string|null $foreignKey Chave estrangeira na tabela filha.
     * @param string|null $localKey Chave local na tabela pai.
     * @return has_many
     */
    protected function has_many($related, $foreignKey = null, $localKey = null): has_many
    {
        $instance   = new $related();
        $foreignKey = $foreignKey ?: $this->get_foreign_key();
        $localKey   = $localKey ?: $this->primaryKey;

        return new has_many($instance->new_query(), $this, $foreignKey, $localKey);
    }

    /**
     * Define uma relação "pertence a" (inverso de has_one/has_many).
     *
     * @param string $related Classe do model pai.
     * @param string|null $foreignKey Chave estrangeira na tabela atual.
     * @param string|null $ownerKey Chave primária na tabela pai.
     * @return belongs_to
     */
    protected function belongs_to($related, $foreignKey = null, $ownerKey = null): belongs_to
    {
        $instance   = new $related();
        $foreignKey = $foreignKey ?: $this->get_foreign_key();
        $ownerKey   = $ownerKey ?: $instance->primaryKey;

        return new belongs_to($instance->new_query(), $this, $foreignKey, $ownerKey);
    }

    /**
     * Define uma relação "um para um".
     *
     * @param string $related Classe do model relacionado.
     * @param string|null $foreignKey Chave estrangeira na tabela filha.
     * @param string|null $localKey Chave local na tabela pai.
     * @return has_one
     */
    protected function has_one($related, $foreignKey = null, $localKey = null): has_one
    {
        $instance   = new $related();
        $foreignKey = $foreignKey ?: $this->get_foreign_key();
        $localKey   = $localKey ?: $this->primaryKey;

        return new has_one($instance->new_query(), $this, $foreignKey, $localKey);
    }

    /**
     * Define uma relação "muitos para muitos" via tabela pivô.
     *
     * @param string $related Classe do model relacionado.
     * @param string|null $table Nome da tabela pivô (auto-gerado se null).
     * @param string|null $foreignPivotKey Chave do model atual na tabela pivô.
     * @param string|null $relatedPivotKey Chave do model relacionado na tabela pivô.
     * @return belongs_to_many
     */
    protected function belongs_to_many($related, $table = null, $foreignPivotKey = null, $relatedPivotKey = null): belongs_to_many
    {
        $instance = new $related();

        $table = $table ?: $this->joining_table($related);

        $foreignPivotKey = $foreignPivotKey ?: $this->get_foreign_key();
        $relatedPivotKey = $relatedPivotKey ?: $instance->get_foreign_key();

        return new belongs_to_many(
            $instance->new_query(),
            $this,
            $table,
            $foreignPivotKey,
            $relatedPivotKey,
            $this->primaryKey,
            $instance->primaryKey
        );
    }

    /**
     * Carrega (ou recarrega) relações do modelo.
     *
     * Sempre consulta o banco — use load_missing() para carregar só o que falta.
     * Aceita caminhos aninhados e closures, como with():
     *   $user->load('characters', 'cash_shop_data');
     *   $user->load(['characters' => fn ($q) => $q->where('CtlCode', 0), 'characters.account']);
     *
     * Relações inexistentes no model são ignoradas (comportamento histórico).
     *
     * @param array|string ...$relations Relações a serem carregadas.
     * @return static
     */
    public function load($relations)
    {
        $relations = $this->only_defined_relations(is_string($relations) ? func_get_args() : (array) $relations);

        if (!empty($relations)) {
            $this->new_query()->load_relations([$this], $relations);
        }

        return $this;
    }

    /**
     * Carrega apenas as relações que ainda não foram carregadas neste model.
     * Em caminhos aninhados ('characters.account'), reaproveita o primeiro nível
     * já carregado e carrega só o restante.
     *
     * @param array|string ...$relations
     * @return static
     */
    public function load_missing($relations)
    {
        $relations = $this->only_defined_relations(is_string($relations) ? func_get_args() : (array) $relations);

        (new collection([$this]))->load_missing($relations);

        return $this;
    }

    /**
     * Remove as entradas cujo primeiro nível não é um método do model.
     */
    protected function only_defined_relations(array $relations): array
    {
        $valid = [];

        foreach ($relations as $name => $constraint) {
            $path = is_int($name) ? (string) $constraint : (string) $name;
            $base = explode('.', $path, 2)[0];

            if ($base !== '' && method_exists($this, $base)) {
                if (is_int($name)) {
                    $valid[] = $constraint;
                } else {
                    $valid[$name] = $constraint;
                }
            }
        }

        return $valid;
    }

    /**
     * Remove as colunas técnicas de pareamento do Eager Loading (mucrm_eager_*)
     * para que não apareçam em to_array()/JSON nem sejam salvas.
     *
     * @internal
     * @return static
     */
    public function strip_eager_attributes()
    {
        foreach (array_keys($this->attributes) as $key) {
            if (str_starts_with((string) $key, 'mucrm_eager_')) {
                unset($this->attributes[$key], $this->original[$key]);
            }
        }

        return $this;
    }

    /**
     * Marca o model como hidratado em uma consulta com mais de um resultado.
     * Em modo debug, o lazy loading é bloqueado só nesses models (risco de N+1).
     *
     * @internal
     * @return static
     */
    public function mark_batch_hydrated(bool $value = true)
    {
        $this->batchHydrated = $value;

        return $this;
    }

    /**
     * true quando o model veio de uma consulta com mais de um resultado.
     */
    public function is_batch_hydrated(): bool
    {
        return $this->batchHydrated;
    }

    /**
     * Define manualmente o valor de uma relação já carregada.
     *
     * @param string $name  Nome da relação.
     * @param mixed  $value model, collection ou null.
     * @return static
     */
    public function set_relation(string $name, $value)
    {
        $this->relations[$name] = $value;

        return $this;
    }

    /**
     * Descarta uma relação carregada (o próximo acesso consulta o banco de novo).
     *
     * @return static
     */
    public function unset_relation(string $name)
    {
        unset($this->relations[$name]);

        return $this;
    }

    /**
     * Indica se a relação já foi carregada (por with(), load() ou acesso anterior).
     */
    public function relation_loaded(string $key): bool
    {
        return array_key_exists($key, $this->relations);
    }

    /**
     * @return array<string, mixed> Relações carregadas, por nome.
     */
    public function get_relations(): array
    {
        return $this->relations;
    }
}
