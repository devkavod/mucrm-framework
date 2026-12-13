<?php

namespace MUCRM\engine\eloquent\concerns;

use MUCRM\engine\eloquent\relations\{belongs_to, belongs_to_many, collection, has_many, has_many_through, has_one, morph_many, morph_one, morph_to};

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
     *   $user->load('orders', 'profile');
     *   $user->load(['orders' => fn ($q) => $q->where('status', 'paid'), 'orders.items']);
     *
     * Relações inexistentes no model são ignoradas (comportamento histórico).
     *
     * @param array|string ...$relations Relações a serem carregadas.
     * @return static
     */
    /**
     * Relação "tem muitos através de": department → employees → time_entries.
     *
     *   return $this->has_many_through(time_entry::class, employee::class);
     *
     * @param string      $related        Model final (time_entry).
     * @param string      $through        Model do meio (employee).
     * @param string|null $firstKey       Chave no meio que aponta para este model (padrão: department_id).
     * @param string|null $secondKey      Chave no final que aponta para o meio (padrão: employee_id).
     * @param string|null $localKey       Chave deste model (padrão: a PK).
     * @param string|null $secondLocalKey Chave do meio (padrão: a PK do meio).
     */
    protected function has_many_through($related, $through, $firstKey = null, $secondKey = null, $localKey = null, $secondLocalKey = null): has_many_through
    {
        $relatedInstance = new $related();
        $throughInstance = new $through();

        return new has_many_through(
            $relatedInstance->new_query(),
            $this,
            $throughInstance,
            $firstKey ?: $this->get_foreign_key(),
            $secondKey ?: $throughInstance->get_foreign_key(),
            $localKey ?: $this->primaryKey,
            $secondLocalKey ?: $throughInstance->primaryKey
        );
    }

    /**
     * Polimórfica "um para muitos": anexos, comentários ou histórico deste model.
     *
     *   return $this->morph_many(attachment::class, 'attachable');   // attachable_type + attachable_id
     *
     * @param string      $related  Model relacionado (attachment).
     * @param string      $name     Prefixo das colunas (attachable).
     * @param string|null $type     Coluna do tipo (padrão: {name}_type).
     * @param string|null $id       Coluna da chave (padrão: {name}_id).
     * @param string|null $localKey Chave deste model (padrão: a PK).
     */
    protected function morph_many($related, string $name, ?string $type = null, ?string $id = null, ?string $localKey = null): morph_many
    {
        $instance = new $related();

        return new morph_many($instance->new_query(), $this, $type ?: "{$name}_type", $id ?: "{$name}_id", $localKey ?: $this->primaryKey);
    }

    /**
     * Polimórfica "um para um" (ex.: a foto de um funcionário).
     */
    protected function morph_one($related, string $name, ?string $type = null, ?string $id = null, ?string $localKey = null): morph_one
    {
        $instance = new $related();

        return new morph_one($instance->new_query(), $this, $type ?: "{$name}_type", $id ?: "{$name}_id", $localKey ?: $this->primaryKey);
    }

    /**
     * Lado inverso da polimórfica: o dono do anexo, de qualquer tipo.
     *
     *   public function attachable() { return $this->morph_to('attachable'); }
     *
     * @param string      $name     Nome da relação e prefixo das colunas (attachable).
     * @param string|null $type     Coluna do tipo (padrão: {name}_type).
     * @param string|null $id       Coluna da chave (padrão: {name}_id).
     * @param string|null $ownerKey Chave do dono (padrão: a PK de cada tipo).
     */
    protected function morph_to(string $name, ?string $type = null, ?string $id = null, ?string $ownerKey = null): morph_to
    {
        return new morph_to($this, $name, $type ?: "{$name}_type", $id ?: "{$name}_id", $ownerKey);
    }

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
     * Em caminhos aninhados ('orders.items'), reaproveita o primeiro nível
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
