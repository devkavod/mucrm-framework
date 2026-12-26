<?php

namespace MUCRM\engine\eloquent\concerns;

use Closure;
use Exception;

/**
 * Trait queries_relationships
 *
 * Queries that use the relations between models:
 *
 * - with(): also loads the relations, in one query for each and not one per row.
 * - with_count(): counts the related rows without loading them.
 * - where_has(): only rows that have a related row matching the conditions.
 * - where_doesnt_have(): only rows that do NOT have it.
 * - where_raw(): a condition written in SQL (send the values separately, with ?).
 * - eager_load_relations(): does the work of with().
 * - apply_counts(): does the work of with_count().
 *
 * Used only by {@see \MUCRM\engine\eloquent\builder}.
 *
 * Inherited from builder:
 * @property array  $with        Relations to load.
 * @property array  $withCounts  Relations to count.
 * @property array  $wheres      WHERE conditions of the query.
 * @property array  $bindings    Values of the ? in the WHERE.
 * @property mixed  $db          Active PDO connection.
 * @property string $table       Main table name.
 * @property string $modelClass  Model class of this query.
 *
 * Inherited from builder / builds_queries:
 * @method \MUCRM\engine\eloquent\builder where_exists(\MUCRM\engine\eloquent\builder $sub, string $boolean, bool $not) Adds EXISTS.
 * @method \MUCRM\engine\eloquent\builder where_column(string $first, string $second, string $boolean) Compares two columns.
 * @method string sanitize_boolean(string $boolean)            Checks and returns 'AND' or 'OR'.
 * @method string sanitize_identifier(string $value)           Quotes a table or column name safely.
 *
 * Inherited from builder:
 * @method \MUCRM\engine\eloquent\model get_model()            Returns an empty instance of the model.
 */
trait queries_relationships
{
    /**
     * Loads these relations together with the rows. All the related rows come in one query per
     * relation, instead of one query for each row: customer::with('orders')->get().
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
     * Counts the related rows: with_count('comments') adds comments_count to each model.
     * @param string|array $relations
     * @return \MUCRM\engine\eloquent\builder
     */
    public function with_count(string|array $relations): \MUCRM\engine\eloquent\builder
    {
        foreach ((array) $relations as $relation) {
            if (!is_string($relation)) {
                throw new \InvalidArgumentException('with_count() recebe só nomes de relação. Para contar com filtro, crie outra relação com a condição.');
            }

            $this->withCounts[] = $relation;
        }

        return $this;
    }

    /**
     * Returns only the rows that have a related row matching the callback's conditions.
     *
     * Example, customers with a paid order:
     *   customer::where_has('orders', fn ($q) => $q->where('status', 'paid'))->get();
     *
     * @param string $relation Name of the relation method on the model.
     * @param Closure $callback Receives the relation's query to add the conditions.
     * @return \MUCRM\engine\eloquent\builder
     * @throws Exception When the relation is not defined on the model.
     */
    public function where_has(string $relation, Closure $callback): \MUCRM\engine\eloquent\builder
    {

        return $this->add_relation_where($relation, $callback, false);
    }

    /**
     * Adds the condition of where_has() and where_doesnt_have().
     */
    private function add_relation_where(string $name, ?Closure $callback, bool $not): \MUCRM\engine\eloquent\builder
    {
        $model = $this->get_model();

        if (!method_exists($model, $name)) {
            throw new Exception("Relação {$name} não existe em " . get_class($model));
        }

        $relation = $model->$name();
        $related  = $relation->get_relation_query();

        // In parentheses: an or_where() of the callback must not bring rows of another parent.
        if ($callback) {
            $related->grouped($callback, 'AND');
        }

        self::strip_order_for_exists($related);

        if ($relation->reads_parent_table()) {
            return $this->add_self_relation_where($relation, $related, $not);
        }

        $relation->add_exists_constraint($related);

        return $this->where_exists($related, 'AND', $not);
    }

    /**
     * For a table related to itself (category.parent_id → category.id). With EXISTS the two
     * sides would have the same table name, and each row would be compared with itself. With IN,
     * the inner query is separate.
     */
    private function add_self_relation_where($relation, \MUCRM\engine\eloquent\builder $related, bool $not): \MUCRM\engine\eloquent\builder
    {
        $inner = $relation->get_eager_match_column();
        $outer = $relation->get_qualified_parent_column();

        // With a NULL in the list, NOT IN would not return any row.
        $related->where_not_null($inner);
        $related->columns        = [$this->sanitize_identifier($inner)];
        $related->selectBindings = [];

        $column = $relation->compares_as_text()
            ? new \MUCRM\engine\eloquent\query\expression($this->grammar->cast_as_text($this->sanitize_identifier($outer)))
            : $outer;

        if (!$not) {
            return $this->where_sub($column, 'IN', $related);
        }

        return $this->where_nested(static function ($query) use ($outer, $column, $related): void {
            $query->where_null($outer)->or_where_sub($column, 'NOT IN', $related);
        });
    }


    /**
     * Adds a condition written in SQL. It goes in as it is: put a ? in place of each value.
     *
     * @param string $sql Condition with ? in place of the values.
     * @param array $bindings Values of the ?, in order.
     * @param string $boolean How it joins the previous conditions ('AND' or 'OR').
     * @return \MUCRM\engine\eloquent\builder
     */
    public function where_raw(string $sql, array $bindings = [], string $boolean = 'AND')
    {
        if (empty($bindings) && (str_contains($sql, '$') || str_contains($sql, "' ."))) {
            throw new Exception(
                "MUCRM Framework Security: O método whereRaw não permite variáveis diretas. " .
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
     * Returns only the rows that do NOT have a related row.
     *
     * With a callback, a row is also returned when it has related rows but none
     * of them matches the callback's conditions.
     *
     * @param string $relation Name of the relation method on the model.
     * @param Closure|null $callback Receives the relation's query to add conditions (optional).
     * @return \MUCRM\engine\eloquent\builder
     * @throws Exception When the relation is not defined on the model.
     */
    public function where_doesnt_have(string $relation, ?Closure $callback = null): \MUCRM\engine\eloquent\builder
    {
        return $this->add_relation_where($relation, $callback, true);
    }

    /**
     * Removes the ORDER BY of the relation (comments() with order_by('id'), for example). EXISTS only
     * asks if a row exists, so the order does not matter, and SQL Server refuses it in a subquery without TOP.
     */
    private static function strip_order_for_exists(\MUCRM\engine\eloquent\builder $query): void
    {
        $query->order  = '';
        $query->limit  = null;
        $query->offset = null;
    }

    /**
     * Loads relations on models that already came from the database.
     *
     * Used by model::load(), model::load_missing(), and collection::load().
     * Does the same as with(), but after the query.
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
     * Adds a column to the SELECT for each parent key. It says, in each row, if the row
     * belongs to that parent: CASE WHEN column = ? THEN 1 ELSE 0 END.
     *
     * The comparison is made by the database and not by PHP, so it follows the rules of the column
     * (upper and lower case as equal, spaces at the end, and so on).
     *
     * @internal
     * @param string $column Column to compare, with the table name.
     * @param array $keys Parent keys; the position of each one is the number in mucrm_eager_{i}.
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
     * Name of the helper column of a parent. These columns are removed from the models afterwards.
     */
    public static function eager_alias(int $index): string
    {
        return "mucrm_eager_{$index}";
    }

    /**
     * How many parents go in each query of with() and with_count().
     * It keeps the query far from SQL Server's limit of 2100 values.
     */
    protected function eager_chunk_size(): int
    {
        return 100;
    }

    /**
     * Groups the names received by with() by their first part.
     *
     * ['items', 'items.proto', 'items.offers' => fn, 'user' => fn] becomes:
     *   items → constraint null, nested ['proto' => null, 'offers' => fn]
     *   user  → constraint fn,   nested []
     *
     * The query of each first part runs only ONCE, and the function of a path with dots
     * applies to the last name (offers), not to the first (items).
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
     * Turns the names after the first dot (path => function or null) into the format of with().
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
     * Loads the relations chosen in with() and puts them on the models.
     *
     * - One query per relation (for each 100 parents), even with several
     *   paths that start with it ('items.proto', 'items.offers').
     * - has_many / belongs_to_many receive a collection; has_one / belongs_to, a model or null.
     * - The database says which parent each row belongs to (select_eager_matches()).
     *
     * @param array $models Models that will receive the relations.
     * @return array The same models, with the relations loaded.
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

            // morph_to: the owners can be of several models, so there is one query for each.
            if ($relation instanceof \MUCRM\engine\eloquent\relations\morph_to) {
                $relation->eager_load($models, $name, $node['constraint'], $this->nested_eager_list($node['nested']));

                continue;
            }

            $keys    = $relation->get_eager_keys($models);
            $matches = [];

            foreach (array_chunk($keys, $this->eager_chunk_size()) as $chunkIndex => $chunk) {
                // Create the relation again for each block: get() clears the query after it runs.
                $chunkRelation = $chunkIndex === 0 ? $relation : $anchor->$name();
                $query         = $chunkRelation->get_query();

                // In parentheses and before the parents' keys: an or_where() of the function
                // must not bring rows of other parents.
                if ($node['constraint']) {
                    $query->grouped($node['constraint'], 'AND');
                }

                $chunkRelation->add_eager_constraints($this->models_with_keys($chunkRelation, $models, $chunk));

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
     * Models whose key is in this block (compared by PHP, exactly equal).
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
     * Reads the helper columns to know the parents of each related row, and removes them from it.
     *
     * @param iterable $related Rows returned by the query of the block.
     * @param array $chunk Keys of the block (position i ↔ mucrm_eager_i).
     * @param array $matches Receives the result: parent key => [rows...]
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
     * Puts the relation on each parent: a collection for "many", a model or null for "one".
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
     * Counts the related rows and puts the numbers on the models.
     *
     * For each relation of with_count(), one query (for each 100 parents) returns the
     * count of every parent: SUM(CASE WHEN column = ? THEN 1 ELSE 0 END).
     * Works for has_many, has_one, belongs_to, and belongs_to_many (counts in the pivot
     * table). The comparison is made by the database.
     *
     * Each model receives a {relation}_count property.
     * Example: $post->comments_count = 15
     *
     * @param array $models Models that will receive the counts.
     * @return array The same models, with the counts.
     */
    protected function apply_counts(array $models): array
    {
        if (empty($models)) {
            return $models;
        }

        foreach ($this->withCounts as $relationName) {
            $firstModel = $models[0];

            if (!method_exists($firstModel, $relationName)) {
                throw new Exception("with_count(): a relação [{$relationName}] não existe em " . get_class($firstModel) . '.');
            }

            $relation = $firstModel->$relationName();

            if (!$relation instanceof \MUCRM\engine\eloquent\relations\relation) {
                throw new Exception("with_count(): [{$relationName}] não retorna uma relação.");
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
                    // Uses the relation's own query, so its global scopes, soft delete, and
                    // conditions also apply to the count.
                    // Create the relation again for each block: get() clears the query (and the joins).
                    $chunkRelation = $chunkIndex === 0 ? $relation : $firstModel->$relationName();
                    $query         = $chunkRelation->get_relation_query();

                    // Only the counts go in the SELECT.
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

                    // A SUM without GROUP BY always returns one row (no TOP or LIMIT needed).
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

                throw $e;
            }

            foreach ($models as $model) {
                $key = $relation->get_eager_parent_key($model);

                $model->set_computed("{$relationName}_count", ($key === null || $key === '')
                    ? 0
                    : ($counts[\MUCRM\engine\eloquent\relations\relation::key_tag($key)] ?? 0));
            }
        }

        return $models;
    }
}
