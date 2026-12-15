<?php

namespace MUCRM\engine\eloquent\concerns;

use BadMethodCallException;
use LogicException;

/**
 * Trait applies_scopes
 *
 * Model scopes on the builder.
 *
 * Local scope: a scope_{name}($query, ...) method on the model becomes ->{name}(...)
 * on the query. It is the builder's only "magic" method.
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
 * Global scope: a condition that joins every query on the model (get, first, find,
 * count, paginate, aggregates, bulk update/destroy, where_has, eager load, and
 * with_count), registered in the model's booted():
 *
 *   protected static function booted(): void
 *   {
 *       static::add_global_scope('company', fn (builder $q) => $q->where('company_id', tenant::id()));
 *   }
 *
 *   invoice::without_global_scope('company')->count();   // head-office report
 *
 * Each global scope's conditions sit in parentheses, ahead of the query's own
 * conditions, which are parenthesized too: an or_where() on the query never
 * slips past the company filter. save() and delete() of a model by key do not
 * go through the scopes (same as soft delete).
 *
 * Used only by {@see \MUCRM\engine\eloquent\builder}.
 */
trait applies_scopes
{
    /**
     * Global scopes on this query: name => callable(builder).
     *
     * @var array<string, callable>
     */
    protected array $globalScopes = [];

    /**
     * Scopes removed with without_global_scope(): name => true.
     *
     * @var array<string, bool>
     */
    protected array $removedScopes = [];

    /**
     * Attaches the model's global scopes to this query and applies their conditions.
     * Called by model::new_query().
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
     * Removes one or more global scopes from this query.
     *
     *   invoice::without_global_scope('company')->get();
     */
    public function without_global_scope(string ...$names): static
    {
        $this->remove_global_scopes($names);

        return $this;
    }

    /**
     * Removes the given global scopes, or all of them when the list is empty.
     *
     * @param list<string> $names
     */
    public function without_global_scopes(array $names = []): static
    {
        $this->remove_global_scopes($names === [] ? null : $names);

        return $this;
    }

    /**
     * Names of the global scopes applied to this query.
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
     * Applies the global scopes that were not removed. Each one becomes a group of
     * conditions marked with 'scope'. The groups stay at the front of the conditions:
     * called when the query is created and after every reset.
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
     * Removes the scope groups (null = all of them) and their bindings.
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
     * Splits global-scope conditions (always at the front) from the query's own.
     *
     * @return array{0: list<array>, 1: list<mixed>, 2: list<array>, 3: list<mixed>}
     *         [scope conditions, their bindings, query conditions, their bindings]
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
     * True when the query has a condition besides the global scopes. Bulk update(),
     * destroy(), and increment() require one: the company scope alone does not
     * authorize changing every row that belongs to it.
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
     * Local scope: ->paid() calls the model's scope_paid($query). The scope may
     * be public or protected; whatever it returns continues the chain (with no
     * return, the query itself continues).
     */
    public function __call(string $method, array $parameters): mixed
    {
        $scope = 'scope_' . $method;

        if ($this->modelClass !== \stdClass::class && method_exists($this->modelClass, $scope)) {
            // exists = true: skips fill (and the fillable check).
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
