<?php

namespace MUCRM\engine\eloquent\concerns;

use BadMethodCallException;
use LogicException;

/**
 * Trait applies_scopes
 *
 * Escopos do model no builder.
 *
 * Escopo local: um método scope_{nome}($query, ...) no model vira ->{nome}(...)
 * na consulta. É o único método "mágico" do builder.
 *
 *   class invoice extends model
 *   {
 *       public function scope_paid(builder $query): void
 *       {
 *           $query->where('status', 'paid');
 *       }
 *
 *       public function scope_issued_in(builder $query, int $year): void
 *       {
 *           $query->where_year('issued_at', $year);
 *       }
 *   }
 *
 *   invoice::paid()->issued_in(2026)->sum('total');
 *
 * Escopo global: condição que entra em toda consulta do model (get, first, find,
 * count, paginate, agregados, update/destroy em massa, where_has, eager load e
 * with_count), registrada no booted() do model:
 *
 *   protected static function booted(): void
 *   {
 *       static::add_global_scope('company', fn (builder $q) => $q->where('company_id', tenant::id()));
 *   }
 *
 *   invoice::without_global_scope('company')->count();   // relatório da matriz
 *
 * As condições de cada escopo global vão entre parênteses e antes das da
 * consulta, que também ficam entre parênteses: um or_where() da consulta nunca
 * escapa do filtro da empresa. O save()/delete() de um model pela chave não
 * passa pelos escopos (como no soft delete).
 *
 * Utilizado exclusivamente por {@see \MUCRM\engine\eloquent\builder}.
 */
trait applies_scopes
{
    /**
     * Escopos globais desta consulta: nome => callable(builder).
     *
     * @var array<string, callable>
     */
    protected array $globalScopes = [];

    /**
     * Escopos tirados com without_global_scope(): nome => true.
     *
     * @var array<string, bool>
     */
    protected array $removedScopes = [];

    /**
     * Liga os escopos globais do model nesta consulta e aplica as condições.
     * Chamado por model::new_query().
     *
     * @param array<string, callable> $scopes
     */
    public function with_global_scopes(array $scopes): static
    {
        $this->globalScopes = $scopes;

        $this->apply_global_scopes();

        return $this;
    }

    /**
     * Tira um ou mais escopos globais desta consulta.
     *
     *   invoice::without_global_scope('company')->get();
     */
    public function without_global_scope(string ...$names): static
    {
        $this->remove_global_scopes($names);

        return $this;
    }

    /**
     * Tira os escopos globais informados, ou todos quando a lista é vazia.
     *
     * @param list<string> $names
     */
    public function without_global_scopes(array $names = []): static
    {
        $this->remove_global_scopes($names === [] ? null : $names);

        return $this;
    }

    /**
     * Nomes dos escopos globais aplicados nesta consulta.
     *
     * @return list<string>
     */
    public function applied_global_scopes(): array
    {
        $names = [];

        foreach ($this->wheres as $where) {
            if (isset($where['scope'])) {
                $names[] = $where['scope'];
            }
        }

        return $names;
    }

    /**
     * Aplica os escopos globais que não foram tirados. Cada um vira um grupo de
     * condições marcado com 'scope'. Os grupos ficam no começo das condições:
     * chamado na criação da consulta e depois de cada reset.
     */
    protected function apply_global_scopes(): void
    {
        foreach ($this->globalScopes as $name => $scope) {
            if (isset($this->removedScopes[$name])) {
                continue;
            }

            $inner = new static($this->db, $this->table, $this->modelClass);
            $inner->primaryKey = $this->primaryKey;

            $scope($inner);

            if ($inner->joins !== [] || $inner->order !== '' || $inner->group !== '' || $inner->havings !== [] || $inner->limit !== null) {
                throw new LogicException("O escopo global [{$name}] de {$this->modelClass} só pode adicionar condições (where).");
            }

            if ($inner->wheres === []) {
                continue;
            }

            $bindings = $inner->get_where_bindings();

            $this->wheres[] = [
                'type'          => 'nested',
                'query'         => $inner,
                'not'           => false,
                'boolean'       => 'AND',
                'scope'         => (string) $name,
                'binding_count' => count($bindings),
            ];

            foreach ($bindings as $binding) {
                $this->bindings[] = $binding;
            }
        }
    }

    /**
     * Tira os grupos dos escopos (null = todos) e os bindings deles.
     *
     * @param list<string>|null $names
     */
    protected function remove_global_scopes(?array $names): void
    {
        foreach ($names ?? array_keys($this->globalScopes) as $name) {
            $this->removedScopes[$name] = true;
        }

        [$scopeWheres, $scopeBindings, $userWheres, $userBindings] = $this->split_scope_wheres();

        $keptWheres   = [];
        $keptBindings = [];
        $position     = 0;

        foreach ($scopeWheres as $where) {
            $slice     = array_slice($scopeBindings, $position, $where['binding_count']);
            $position += $where['binding_count'];

            if (isset($this->removedScopes[$where['scope']])) {
                continue;
            }

            $keptWheres[] = $where;

            foreach ($slice as $binding) {
                $keptBindings[] = $binding;
            }
        }

        $this->wheres   = array_merge($keptWheres, $userWheres);
        $this->bindings = array_merge($keptBindings, $userBindings);
    }

    /**
     * Separa as condições dos escopos globais (sempre no começo) das da consulta.
     *
     * @return array{0: list<array>, 1: list<mixed>, 2: list<array>, 3: list<mixed>}
     *         [condições dos escopos, bindings deles, condições da consulta, bindings delas]
     */
    protected function split_scope_wheres(): array
    {
        $scopeWheres = [];
        $count       = 0;

        foreach ($this->wheres as $where) {
            if (!isset($where['scope'])) {
                break;
            }

            $scopeWheres[] = $where;
            $count        += $where['binding_count'];
        }

        $bindings = $this->get_where_bindings();

        return [
            $scopeWheres,
            array_slice($bindings, 0, $count),
            array_slice($this->wheres, count($scopeWheres)),
            array_slice($bindings, $count),
        ];
    }

    /**
     * true quando a consulta tem condição além dos escopos globais. update(),
     * destroy() e increment() em massa exigem uma: o escopo da empresa sozinho
     * não autoriza mexer em todas as linhas dela.
     */
    public function has_user_wheres(): bool
    {
        foreach ($this->wheres as $where) {
            if (!isset($where['scope'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Escopo local: ->paid() chama scope_paid(\$query) do model. O escopo pode
     * ser public ou protected; o que ele devolver segue na cadeia (sem retorno,
     * segue a própria consulta).
     */
    public function __call(string $method, array $parameters): mixed
    {
        $scope = 'scope_' . $method;

        if ($this->modelClass !== \stdClass::class && method_exists($this->modelClass, $scope)) {
            // exists = true: não passa pelo fill (nem pela checagem de fillable).
            $model = new $this->modelClass([], true);
            $query = $this;

            $result = (function () use ($scope, $query, $parameters) {
                return $this->$scope($query, ...$parameters);
            })->call($model);

            return $result ?? $this;
        }

        throw new BadMethodCallException("Método {$method}() não existe no builder nem como {$scope}() em {$this->modelClass}.");
    }
}
