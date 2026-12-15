<?php

namespace MUCRM\engine\eloquent\concerns;

use Closure;
use Exception;

/**
 * Trait queries_relationships
 *
 * Eager loading and query constraints based on relations between models:
 *
 * - with(): eager-load relations (has_one, has_many, belongs_to, belongs_to_many).
 * - with_count(): count related rows without loading the data.
 * - where_has(): keep results that have a relation matching the conditions.
 * - where_doesnt_have(): keep results that do NOT have a relation.
 * - where_raw(): a WHERE clause with raw SQL (injection-safe bindings).
 * - eager_load_relations(): resolves and injects the relations into the models.
 * - apply_counts(): injects the counts into the models with an optimized GROUP BY.
 *
 * Used only by {@see \MUCRM\engine\eloquent\builder}.
 *
 * Inherited from builder:
 * @property array  $with        Relations registered for eager loading.
 * @property array  $withCounts  Relations registered for counting.
 * @property array  $wheres      WHERE conditions of the query.
 * @property array  $bindings    Parameter bindings of the query.
 * @property mixed  $db          Active PDO connection.
 * @property string $table       Main table name.
 * @property string $modelClass  FQCN of the model being queried.
 *
 * Inherited from builder / builds_queries:
 * @method \MUCRM\engine\eloquent\builder where_exists(\MUCRM\engine\eloquent\builder $sub, string $boolean, bool $not) Adds EXISTS.
 * @method \MUCRM\engine\eloquent\builder where_column(string $first, string $second, string $boolean) Compares two columns.
 * @method string sanitize_boolean(string $boolean)            Validates and normalizes 'AND'/'OR'.
 * @method string sanitize_identifier(string $value)           Escapes an SQL identifier.
 *
 * Inherited from builder:
 * @method \MUCRM\engine\eloquent\model get_model()            Returns a model instance for introspection.
 */
trait queries_relationships
{
    /**
     * Sets relations for eager loading.
     * @param mixed $relations
     * @return \MUCRM\engine\eloquent\builder
     */
    public function with($relations): self
    {
        if (is_string($relations)) {
            $relations = func_get_args();
        }
        $this->with = array_merge($this->with, (array) $relations);

        return $this;
    }

    /**
     * Sets relations for eager loading with a count.
     * @param string|array $relations
     * @return \MUCRM\engine\eloquent\builder
     */
    public function with_count(string|array $relations): \MUCRM\engine\eloquent\builder
    {
        $this->withCounts = array_merge($this->withCounts, (array) $relations);

        return $this;
    }

    /**
     * Adds a constraint based on a relation existing.
     *
     * Keeps rows of the main query only when they have that
     * relation and it matches the callback's conditions.
     *
     * @param string $relation Name of the relation method on the model.
     * @param Closure $callback Callback that adds conditions to the relation query.
     * @return \MUCRM\engine\eloquent\builder
     * @throws Exception When the relation is not defined on the model.
     */
    public function where_has(string $relation, Closure $callback): \MUCRM\engine\eloquent\builder
    {

        $model = $this->get_model();

        if (!method_exists($model, $relation)) {
            throw new Exception("Relação {$relation} não existe em " . get_class($model));
        }

        $relationInstance = $model->$relation();

        $relatedQuery = $relationInstance->get_relation_query();

        // the caller's callback
        $callback($relatedQuery);

        // link between the tables
        $relationInstance->add_exists_constraint($relatedQuery);
        self::strip_order_for_exists($relatedQuery);

        return $this->where_exists($relatedQuery);
    }

    /**
     * Adds a raw WHERE constraint to the query.
     *
     * @param string $sql SQL string with placeholders (?).
     * @param array $bindings Values for the placeholders.
     * @param string $boolean Boolean operator ('AND' or 'OR').
     * @return \MUCRM\engine\eloquent\builder
     */
    public function where_raw(string $sql, array $bindings = [], string $boolean = 'AND')
    {
        if (empty($bindings) && (str_contains($sql, '$') || str_contains($sql, "' ."))) {
            throw new Exception(
                "MUCRM Game Framework Security: O método whereRaw não permite variáveis diretas. " .
                "Utilize '?' e passe os valores via array de bindings para evitar SQL Injection."
            );
        }

        $this->wheres[] = [
            'type'    => 'raw',
            'sql'     => $sql,
            'boolean' => $this->sanitize_boolean($boolean),
        ];

        foreach ($bindings as $binding) {
            $this->bindings[] = $binding;
        }

        return $this;
    }

    /**
     * Adds a constraint based on a relation being absent.
     *
     * Keeps rows of the main query only when they do NOT have that
     * relation, or the relation does not match
     * the callback's conditions.
     *
     * @param string $relation Name of the relation method on the model.
     * @param Closure|null $callback Optional callback that adds conditions to the relation query.
     * @return \MUCRM\engine\eloquent\builder
     * @throws Exception When the relation is not defined on the model.
     */
    public function where_doesnt_have(string $relation, ?Closure $callback = null): \MUCRM\engine\eloquent\builder
    {
        $model = $this->get_model();

        if (!method_exists($model, $relation)) {
            throw new Exception("Relação {$relation} não existe em " . get_class($model));
        }

        $relationInstance = $model->$relation();

        $relatedQuery = $relationInstance->get_relation_query();

        if ($callback) {
            $callback($relatedQuery);
        }

        // link between the tables
        $relationInstance->add_exists_constraint($relatedQuery);
        self::strip_order_for_exists($relatedQuery);

        return $this->where_exists($relatedQuery, 'and', true);
    }

    /**
     * EXISTS only asks whether a row exists: the relation's ORDER BY (comments() with
     * order_by('id'), for example) does not apply, and SQL Server rejects ORDER BY in a subquery without TOP.
     */
    private static function strip_order_for_exists(\MUCRM\engine\eloquent\builder $query): void
    {
        $query->order  = '';
        $query->limit  = null;
        $query->offset = null;
    }

    /**
     * Eager-loads the given relations onto models that are already loaded.
     *
     * Used by model::load(), model::load_missing(), and collection::load().
     * Same as with() applied to existing results.
     *
     * @internal
     * @param array $models Models (of the same class) that will receive the relations.
     * @param array $relations E.g. ['orders', 'department.employees' => fn ($q) => ...]
     * @return array The same models, with the relations set.
     */
    public function load_relations(array $models, array $relations): array
    {
        $models = array_values($models);

        if (empty($models) || empty($relations)) {
            return $models;
        }

        $this->with = $relations;

        try {
            return $this->eager_load_relations($models);
        } finally {
            $this->with = [];
        }
    }

    /**
     * Adds one SELECT column per parent key that says, for each row,
     * whether it belongs to that parent: CASE WHEN column = ? THEN 1 ELSE 0 END.
     *
     * Matching is left to the database, so it follows each driver and column's comparison
     * rules (case-insensitive collation, trailing spaces, and so on).
     *
     * @internal
     * @param string $column Qualified column being compared.
     * @param array $keys Parent keys, in the order of the mucrm_eager_{i} indexes.
     * @return \MUCRM\engine\eloquent\builder
     */
    public function select_eager_matches(string $column, array $keys): \MUCRM\engine\eloquent\builder
    {
        $safe = $this->sanitize_identifier($column);

        foreach (array_values($keys) as $index => $key) {
            $alias                = $this->sanitize_identifier(self::eager_alias($index));
            $this->columns[]      = "CASE WHEN {$safe} = ? THEN 1 ELSE 0 END AS {$alias}";
            $this->selectBindings[] = $key;
        }

        return $this;
    }

    /**
     * Prefix of the match columns removed from the models after eager loading.
     */
    public static function eager_alias(int $index): string
    {
        return "mucrm_eager_{$index}";
    }

    /**
     * How many parent keys per eager-load or count query.
     * Keeps the parameter total away from SQL Server's limit (2100).
     */
    protected function eager_chunk_size(): int
    {
        return 100;
    }

    /**
     * Groups with() entries by the base relation.
     *
     * ['items', 'items.proto', 'items.offers' => fn, 'user' => fn] vira:
     *   items → constraint null, nested ['proto' => null, 'offers' => fn]
     *   user  → constraint fn,   nested []
     *
     * Each base relation is queried ONCE, and a nested path's closure
     * is applied at the last level (offers), not the first (items).
     *
     * @return array<string, array{constraint: ?Closure, nested: array<string, ?Closure>}>
     */
    protected function parse_eager_tree(array $relations): array
    {
        $tree = [];

        foreach ($relations as $name => $constraint) {
            if (is_int($name)) {
                $name       = $constraint;
                $constraint = null;
            }

            $name = trim((string) $name);

            if ($name === '') {
                continue;
            }

            $constraint   = $constraint instanceof Closure ? $constraint : null;
            [$base, $rest] = array_pad(explode('.', $name, 2), 2, null);

            $tree[$base] ??= ['constraint' => null, 'nested' => []];

            if ($rest === null || $rest === '') {
                if ($constraint) {
                    $tree[$base]['constraint'] = $constraint;
                }

                continue;
            }

            if ($constraint || !array_key_exists($rest, $tree[$base]['nested'])) {
                $tree[$base]['nested'][$rest] = $constraint;
            }
        }

        return $tree;
    }

    /**
     * Turns the nested map (path => closure|null) into the shape with() accepts.
     */
    protected function nested_eager_list(array $nested): array
    {
        $list = [];

        foreach ($nested as $path => $constraint) {
            if ($constraint) {
                $list[$path] = $constraint;
            } else {
                $list[] = $path;
            }
        }

        return $list;
    }

    /**
     * Resolves and loads the relations previously set with `with()`.
     *
     * - One query per base relation (per block of 100 parents), even with several
     *   nested paths ('items.proto', 'items.offers').
     * - has_many / belongs_to_many receive a collection; has_one / belongs_to receive model|null.
     * - Matching parent to related is decided by the database (select_eager_matches()).
     *
     * @param array $models Parent model instances.
     * @return array The models with the relations injected.
     * @throws Exception When a requested relation is not present on the model.
     */
    protected function eager_load_relations(array $models)
    {
        $models = array_values($models);

        if (empty($models)) {
            return $models;
        }

        foreach ($this->parse_eager_tree($this->with) as $name => $node) {
            $anchor = $models[0];

            if (!method_exists($anchor, $name)) {
                throw new Exception("MUCRM Error: Relação [{$name}] não definida.");
            }

            $relation = $anchor->$name();

            if (!$relation instanceof \MUCRM\engine\eloquent\relations\relation) {
                throw new Exception("MUCRM Error: [{$name}] não retorna uma relação.");
            }

            // Inverse polymorphic: one query per owner type.
            if ($relation instanceof \MUCRM\engine\eloquent\relations\morph_to) {
                $relation->eager_load($models, $name, $node['constraint'], $this->nested_eager_list($node['nested']));

                continue;
            }

            $keys    = $relation->get_eager_keys($models);
            $matches = [];

            foreach (array_chunk($keys, $this->eager_chunk_size()) as $chunkIndex => $chunk) {
                // A fresh relation per block: get() resets the builder after it runs.
                $chunkRelation = $chunkIndex === 0 ? $relation : $anchor->$name();
                $query         = $chunkRelation->get_query();

                $chunkRelation->add_eager_constraints($this->models_with_keys($chunkRelation, $models, $chunk));

                if ($node['constraint']) {
                    ($node['constraint'])($query);
                }

                if (!empty($node['nested'])) {
                    $query->with($this->nested_eager_list($node['nested']));
                }

                $query->select_eager_matches($chunkRelation->get_eager_match_column(), $chunk);

                $this->collect_eager_matches($query->get(), $chunk, $matches);
            }

            $this->assign_eager_matches($models, $name, $relation, $matches);
        }

        return $models;
    }

    /**
     * Models whose key is in the block (PHP's exact comparison).
     */
    protected function models_with_keys($relation, array $models, array $chunk): array
    {
        $wanted = [];

        foreach ($chunk as $key) {
            $wanted[\MUCRM\engine\eloquent\relations\relation::key_tag($key)] = true;
        }

        return array_values(array_filter($models, function ($model) use ($relation, $wanted) {
            $key = $relation->get_eager_parent_key($model);

            return $key !== null && $key !== '' && isset($wanted[\MUCRM\engine\eloquent\relations\relation::key_tag($key)]);
        }));
    }

    /**
     * Reads each related row's match columns and removes them from the model.
     *
     * @param iterable $related Rows returned by the block's query.
     * @param array $chunk Keys in the block (index i ↔ mucrm_eager_i).
     * @param array $matches Accumulator: key_tag => [rows...]
     */
    protected function collect_eager_matches(iterable $related, array $chunk, array &$matches): void
    {
        foreach ($related as $record) {
            $attributes = $record instanceof \MUCRM\engine\eloquent\model
                ? $record->get_attributes()
                : (array) $record;

            foreach ($chunk as $index => $key) {
                if ((int) ($attributes[self::eager_alias($index)] ?? 0) === 1) {
                    $matches[\MUCRM\engine\eloquent\relations\relation::key_tag($key)][] = $record;
                }
            }

            if ($record instanceof \MUCRM\engine\eloquent\model) {
                $record->strip_eager_attributes();
            }
        }
    }

    /**
     * Sets the relation on each parent: a collection for "many", model|null for "one".
     */
    protected function assign_eager_matches(array $models, string $name, $relation, array $matches): void
    {
        $many = $relation->is_eager_many();

        foreach ($models as $model) {
            $key   = $relation->get_eager_parent_key($model);
            $found = ($key === null || $key === '')
                ? []
                : ($matches[\MUCRM\engine\eloquent\relations\relation::key_tag($key)] ?? []);

            $model->set_relation(
                $name,
                $many ? new \MUCRM\engine\eloquent\relations\collection($found) : ($found[0] ?? null)
            );
        }
    }

    /**
     * Applies relation counts to the results.
     *
     * For each relation registered with with_count(), one query (per block
     * of 100 parents) returns SUM(CASE WHEN column = ? THEN 1 ELSE 0 END) per parent.
     * Works for has_many, has_one, belongs_to, and belongs_to_many (counts on the pivot)
     * and follows the database's comparison rules.
     *
     * Each model receives a {relation}_count property.
     * Example: $post->comments_count = 15
     *
     * @param array $models Already hydrated models.
     * @return array The same models with the counts injected.
     */
    protected function apply_counts(array $models): array
    {
        if (empty($models)) {
            return $models;
        }

        foreach ($this->withCounts as $relationName) {
            $firstModel = $models[0];

            // Whether the model has the relation method
            if (!method_exists($firstModel, $relationName)) {
                continue;
            }

            $relation = $firstModel->$relationName();

            if (!$relation instanceof \MUCRM\engine\eloquent\relations\relation) {
                continue;
            }

            if ($relation instanceof \MUCRM\engine\eloquent\relations\morph_to) {
                throw new \LogicException("with_count('{$relationName}') não funciona em morph_to: o dono pode estar em qualquer tabela.");
            }

            $column = $relation->get_eager_match_column();
            $table  = $relation->get_count_table();
            $keys   = $relation->get_eager_keys($models);
            $counts = [];

            try {
                foreach (array_chunk($keys, $this->eager_chunk_size()) as $chunkIndex => $chunk) {
                    // The relation's own query: the count includes its global scopes, soft
                    // delete, and fixed conditions (polymorphic type, joins).
                    // A fresh relation per block: get() clears the query (and the joins).
                    $chunkRelation = $chunkIndex === 0 ? $relation : $firstModel->$relationName();
                    $query         = $chunkRelation->get_relation_query();

                    // Only the aggregate in the SELECT.
                    $query->columns        = ['*'];
                    $query->selectBindings = [];
                    $query->order          = '';
                    $query->limit          = null;
                    $query->offset         = null;
                    $query->with           = [];
                    $query->withCounts     = [];

                    $safe  = $this->sanitize_identifier($column);
                    $sums  = [];

                    foreach ($chunk as $index => $key) {
                        $sums[] = "SUM(CASE WHEN {$safe} = ? THEN 1 ELSE 0 END) AS " . $this->sanitize_identifier("mucrm_count_{$index}");
                    }

                    // An aggregate with no GROUP BY: always one row (no TOP/LIMIT needed).
                    $row = $query->select_raw(implode(', ', $sums), $chunk)->where_in($column, $chunk)->get()->first();
                    $row = $row instanceof \MUCRM\engine\eloquent\model ? $row->get_attributes() : (array) $row;

                    foreach ($chunk as $index => $key) {
                        $counts[\MUCRM\engine\eloquent\relations\relation::key_tag($key)] = (int) ($row["mucrm_count_{$index}"] ?? 0);
                    }
                }
            } catch (\Throwable $e) {
                \MUCRM\engine\support\log::error('builder@applyCounts falhou', [
                    'relation' => $relationName,
                    'table'    => $table,
                    'message'  => $e->getMessage(),
                ]);

                // On error, set 0 so the view does not break
                $counts = [];
            }

            foreach ($models as $model) {
                $key = $relation->get_eager_parent_key($model);

                $model->{"{$relationName}_count"} = ($key === null || $key === '')
                    ? 0
                    : ($counts[\MUCRM\engine\eloquent\relations\relation::key_tag($key)] ?? 0);
            }
        }

        return $models;
    }
}
