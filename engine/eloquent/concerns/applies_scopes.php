<?php

namespace MUCRM\engine\eloquent\concerns;

use BadMethodCallException;
use LogicException;

/**
 * Trait applies_scopes
 *
 * Model scopes: ready-made filters that the queries of a model can use.
 *
 * Local scope: a scope_{name}($query, ...) method on the model can be called as
 * ->{name}(...) on the query.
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
 * Global scope: a condition added by itself to every query of the model (get, first, find,
 * count, paginate, totals, update and destroy of many rows, where_has, with, and
 * with_count). It is registered in the model's booted():
 *
 *   protected static function booted(): void
 *   {
 *       static::add_global_scope('company', fn (builder $q) => $q->where('company_id', tenant::id()));
 *   }
 *
 *   invoice::without_global_scope('company')->count();   // head-office report
 *
 * The conditions of each global scope go in parentheses, before the query's own
 * conditions, which also get parentheses: an or_where() in the query never
 * returns rows of another company. save() and delete() of one model use its key and do
 * not go through the scopes (the same happens with soft delete).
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
     * Gives this query the model's global scopes and applies their conditions.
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
            if (isset($where['scope']) && $where['scope'] !== self::PARENT_LINK) {
                $names[] = $where['scope'];
            }
        }

        return $names;
    }

    /**
     * Applies the global scopes that were not removed. Each one becomes a group of
     * conditions marked with 'scope', always before the others. Called when the query is
     * created and each time it is cleared.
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
     * Removes the conditions of the scopes (null = all of them) and their values.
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
     * Separates the conditions of the global scopes (always the first ones) from the query's own.
     *
     * @return array{0: list<array>, 1: list<mixed>, 2: list<array>, 3: list<mixed>}
     *         [scope conditions, their values, query conditions, their values]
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
     * Does the query have a condition besides the global scopes? update(), destroy() and
     * increment() of many rows require one: the company filter alone is not enough
     * to change all the rows of that company.
     */
    public function has_user_wheres(): bool
    {
        foreach ($this->wheres as $where) {
            if (!isset($where['scope']) || $where['scope'] === self::PARENT_LINK) {
                return true;
            }
        }

        return false;
    }

    /**
     * @internal Marks the conditions added from position $from on as the link to one parent
     * (WHERE customer_id = 5). Like a global scope, they stay before the query's own
     * conditions, and an OR in those does not bring rows of another parent.
     */
    public function mark_parent_link(int $from, int $bindingsBefore): void
    {
        $count = count($this->bindings) - $bindingsBefore;

        for ($i = $from; $i < count($this->wheres); $i++) {
            $this->wheres[$i]['scope']         = self::PARENT_LINK;
            $this->wheres[$i]['binding_count'] = $count;

            // The first condition keeps all the values of the link.
            $count = 0;
        }
    }

    /**
     * @internal Removes the link to one parent and keeps the rest. The relation's own conditions
     * go in parentheses, so whatever is added later applies to all of them.
     */
    public function remove_parent_link(): void
    {
        $this->remove_global_scopes([self::PARENT_LINK]);
        unset($this->removedScopes[self::PARENT_LINK]);

        [, , $userWheres] = $this->split_scope_wheres();

        if (self::has_or($userWheres)) {
            $this->nest_existing_wheres();
        }
    }

    /**
     * Runs $callback and, if it adds an OR, puts what it added in parentheses, so the OR
     * does not affect the conditions that were already there.
     *
     * @internal
     * @param string|null $boolean How the group joins the previous conditions (AND/OR); null = the way its first condition asked.
     */
    public function grouped(callable $callback, ?string $boolean = null): mixed
    {
        [, , $before]  = $this->split_scope_wheres();
        $result        = $callback($this);
        [$scopeWheres, $scopeBindings, $wheres, $bindings] = $this->split_scope_wheres();

        $added = array_slice($wheres, count($before));

        if (!self::has_or($added)) {
            return $result;
        }

        $inner         = new static($this->db, $this->table, $this->modelClass);
        $inner->wheres = $added;

        $group = [
            'type'    => 'nested',
            'query'   => $inner,
            'not'     => false,
            'boolean' => $boolean ?? ($added[0]['boolean'] ?? 'AND'),
        ];

        $this->wheres   = array_merge($scopeWheres, array_slice($wheres, 0, count($before)), [$group]);
        $this->bindings = array_merge($scopeBindings, $bindings);

        return $result;
    }

    private static function has_or(array $wheres): bool
    {
        foreach ($wheres as $where) {
            if (strtoupper((string) ($where['boolean'] ?? 'AND')) === 'OR') {
                return true;
            }
        }

        return false;
    }

    /**
     * Removes the query's own conditions. The global scopes and the link to the parent stay:
     * $customer->orders()->destroy($id) only deletes an order of that customer.
     */
    protected function forget_user_wheres(): void
    {
        [$this->wheres, $this->bindings] = $this->split_scope_wheres();
    }

    /**
     * PHP calls this when the method does not exist here: ->paid() runs the model's
     * scope_paid($query). The scope may be public or protected. If it returns something, the next
     * methods are called on that; if not, on the query.
     */
    public function __call(string $method, array $parameters): mixed
    {
        $scope = 'scope_' . $method;

        if ($this->modelClass !== \stdClass::class && method_exists($this->modelClass, $scope)) {
            // exists = true: creates the model without checking $fillable.
            $model = new $this->modelClass([], true);
            $query = $this;

            $run = (function () use ($scope, $query, $parameters) {
                return $this->$scope($query, ...$parameters);
            })->bindTo($model, $model);

            $result = $this->grouped($run);

            return $result ?? $this;
        }

        throw new BadMethodCallException("Método {$method}() não existe no builder nem como {$scope}() em {$this->modelClass}.");
    }
}
