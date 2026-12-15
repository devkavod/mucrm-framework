<?php

namespace MUCRM\engine\eloquent\relations;

use MUCRM\engine\eloquent\{builder, model};

/**
 * Base class for every ORM relation.
 * Shared behavior for has_one, has_many, belongs_to, and belongs_to_many.
 * Acts as a proxy for the underlying query builder.
 */
abstract class relation
{
    /**
     * Builder for the related table.
     */
    protected builder $query;

    /**
     * Parent model that owns the relation.
     */
    protected model $parent;

    /**
     * Foreign key column name.
     */
    protected string $foreignKey;

    /**
     * Local key column name.
     */
    protected string $localKey;

    /**
     * @param builder $query Query builder for the related table.
     * @param model $parent Parent model of the relation.
     * @param string $foreignKey Foreign key column name.
     * @param string $localKey Local key column name.
     */
    public function __construct(builder $query, model $parent, string $foreignKey, string $localKey)
    {
        $this->query      = $query;
        $this->parent     = $parent;
        $this->foreignKey = $foreignKey;
        $this->localKey   = $localKey;
    }

    /**
     * Qualified foreign key name.
     *
     * @return string Qualified name (e.g. 'posts.user_id').
     */
    abstract public function get_qualified_foreign_key_name(): string;

    /**
     * Qualified owner key name.
     *
     * @return string Qualified name (e.g. 'users.id').
     */
    abstract public function get_qualified_owner_key_name(): string;

    /**
     * Forwards unknown calls to the relation's builder.
     *
     * Query builder methods can be chained from the relation:
     * $this->has_many(...)->select(...)->where(...)->get()
     *
     * @param string $method Method name.
     * @param array $parameters Arguments passed to the method.
     * @return mixed This relation, or the builder's result.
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
     * Foreign key column name.
     *
     * @return string
     */
    public function get_foreign_key(): string
    {
        return $this->foreignKey;
    }

    /**
     * Local key column name.
     *
     * @return string
     */
    public function get_local_key(): string
    {
        return $this->localKey;
    }

    /**
     * WHERE constraints for direct access ($model->relation).
     *
     * Limits the query to rows that belong to the current parent.
     */
    abstract public function add_constraints(): void;

    /**
     * WHERE IN constraints for eager loading (with()).
     *
     * @param array $models Parent models whose keys are loaded in one batch.
     */
    abstract public function add_eager_constraints(array $models): void;

    // Eager loading and counts

    /**
     * Qualified column on the related query compared with the parent key
     * during eager loading and with_count(). The database does the comparison,
     * so collation and trailing spaces follow each driver.
     */
    abstract public function get_eager_match_column(): string;

    /**
     * Parent value used for matching (read from attributes, so it does not
     * trigger lazy loading).
     */
    abstract public function get_eager_parent_key(model $model): mixed;

    /**
     * True when the relation returns many records (a Collection).
     */
    public function is_eager_many(): bool
    {
        return false;
    }

    /**
     * Table where with_count() counts related records.
     */
    public function get_count_table(): string
    {
        return $this->query->get_table();
    }

    /**
     * Distinct parent keys (exact PHP comparison).
     * null and '' are skipped — they do not point at a record.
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
     * Exact key identity (type plus value) for indexing in PHP.
     */
    public static function key_tag(mixed $key): string
    {
        return (is_int($key) ? 'i:' : 's:') . (string) $key;
    }

    /**
     * Reads a raw model attribute (accepts "table.column").
     */
    protected function raw_attribute(model $model, string $key): mixed
    {
        if (str_contains($key, '.')) {
            $key = substr($key, strrpos($key, '.') + 1);
        }

        return $model->get_attributes()[$key] ?? null;
    }

    /**
     * Constraint that matches no rows (parent with no key).
     * Uses raw SQL: where('1', '=', '0') would look for a column named [1].
     */
    protected function constrain_to_nothing(): void
    {
        $this->query->where_raw('1 = 0');
    }

    /**
     * Returns this relation's query builder.
     *
     * Useful when you need to work on the SQL directly while it is being built.
     *
     * @return builder
     */
    public function get_query(): builder
    {
        $this->query->reset_wheres();

        return $this->query;
    }

    /**
     * Related query with the relation's fixed conditions, but not tied to one
     * parent: the polymorphic type, the pivot table's soft delete. Used by
     * where_has(), where_doesnt_have(), and with_count().
     */
    public function get_relation_query(): builder
    {
        return $this->get_query();
    }

    /**
     * Ties the related query to the parent in where_has() / where_doesnt_have():
     * parent key = foreign key. Polymorphic relations compare both as text.
     */
    public function add_exists_constraint(builder $query): void
    {
        $query->where_column($this->get_qualified_owner_key_name(), $this->get_qualified_foreign_key_name());
    }

    /**
     * Cascades drop onto the records loaded by this relation.
     *
     * @param string|null $childRelation Child relation to cascade into (optional).
     */
    public function drop(?string $childRelation = null): void
    {
        // Run the relation query (get() returns the collection)
        $collection = $this->get();

        // If there are records, drop them through the collection itself.
        if ($collection && method_exists($collection, 'drop')) {
            $collection->drop($childRelation);
        }
    }
}
