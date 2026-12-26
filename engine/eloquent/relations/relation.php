<?php

namespace MUCRM\engine\eloquent\relations;

use MUCRM\engine\eloquent\{builder, model};

/**
 * Base class of all the relations between models.
 * Has what is equal in has_one, has_many, belongs_to, belongs_to_many and the others.
 * The query methods (where, order_by...) can be called directly on a relation.
 */
abstract class relation
{
    /**
     * Query of the related table.
     */
    protected builder $query;

    /**
     * Model that has the relation.
     */
    protected model $parent;

    /**
     * Foreign key column.
     */
    protected string $foreignKey;

    /**
     * Column of the local key.
     */
    protected string $localKey;

    /**
     * @param builder $query Query of the related table.
     * @param model $parent Model that has the relation.
     * @param string $foreignKey Foreign key column.
     * @param string $localKey Column of the local key.
     */
    public function __construct(builder $query, model $parent, string $foreignKey, string $localKey)
    {
        $this->query      = $query;
        $this->parent     = $parent;
        $this->foreignKey = $foreignKey;
        $this->localKey   = $localKey;
    }

    /**
     * Foreign key with the table name in front.
     *
     * @return string E.g. 'posts.user_id'
     */
    abstract public function get_qualified_foreign_key_name(): string;

    /**
     * Key of the owner with the table name in front.
     *
     * @return string E.g. 'users.id'
     */
    abstract public function get_qualified_owner_key_name(): string;

    /**
     * Calls on the query the methods that do not exist here.
     *
     * That is why a relation accepts the query methods:
     * $this->has_many(...)->select(...)->where(...)->get()
     *
     * @param string $method Method name.
     * @param array $parameters Arguments of the call.
     * @return mixed This relation, or what the query returned.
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
     * Returns the name of the foreign key column.
     *
     * @return string
     */
    public function get_foreign_key(): string
    {
        return $this->foreignKey;
    }

    /**
     * Returns the name of the local key column.
     *
     * @return string
     */
    public function get_local_key(): string
    {
        return $this->localKey;
    }

    /**
     * Limits the query to the rows of one parent ($model->relation).
     *
     * It is the WHERE that compares the foreign key with the parent's key.
     */
    abstract public function add_constraints(): void;

    /**
     * Limits the query to the rows of several parents at once (with()).
     *
     * @param array $models The parents. Their keys go in one WHERE IN.
     */
    abstract public function add_eager_constraints(array $models): void;

    // with() and with_count()

    /**
     * Column of the related query compared with the parent's key in with() and
     * with_count(). The comparison is made by the database, so it follows the rules
     * of the column (upper and lower case, spaces at the end).
     */
    abstract public function get_eager_match_column(): string;

    /**
     * Value of the parent used in the comparison. It reads the attribute directly, so it never
     * loads a relation by mistake.
     */
    abstract public function get_eager_parent_key(model $model): mixed;

    /**
     * true when the relation returns a list (collection).
     */
    public function is_eager_many(): bool
    {
        return false;
    }

    /**
     * Table where with_count() counts the related rows.
     */
    public function get_count_table(): string
    {
        return $this->query->get_table();
    }

    /**
     * The different keys of the parents (compared by PHP, exactly equal).
     * null and '' are skipped, because they do not point to any record.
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
     * Text that identifies a key by its type and value, to use as an array key in PHP.
     */
    public static function key_tag(mixed $key): string
    {
        return (is_int($key) ? 'i:' : 's:') . (string) $key;
    }

    /**
     * Reads an attribute directly from the model (accepts "table.column").
     */
    protected function raw_attribute(model $model, string $key): mixed
    {
        if (str_contains($key, '.')) {
            $key = substr($key, strrpos($key, '.') + 1);
        }

        return $model->get_attributes()[$key] ?? null;
    }

    /**
     * Makes the query return no rows (the parent has no key).
     * Written in SQL because where('1', '=', '0') would look for a column named [1].
     */
    protected function constrain_to_nothing(): void
    {
        $this->query->where_raw('1 = 0');
    }

    /**
     * Adds the conditions that link the query to one parent and marks them. with()
     * and where_has() can then remove only these and keep the ones written in the relation's
     * method (->where('status', 'paid')).
     */
    protected function link_to_parent(\Closure $constraints): void
    {
        $wheres   = count($this->query->get_wheres());
        $bindings = count($this->query->get_bindings());

        $constraints();

        $this->query->mark_parent_link($wheres, $bindings);
    }

    /**
     * Returns the query of this relation without the link to one parent. The conditions
     * written in the relation's method stay.
     *
     * Useful to change the query directly before it runs.
     *
     * @return builder
     */
    public function get_query(): builder
    {
        $this->query->remove_parent_link();

        return $this->query;
    }

    /**
     * Query of the related rows without the link to one parent, but with the fixed conditions
     * of the relation (the type in a polymorphic one, the soft delete of a middle table). Used by
     * where_has(), where_doesnt_have(), and with_count().
     */
    public function get_relation_query(): builder
    {
        return $this->get_query();
    }

    /**
     * Links the related query to the main query in where_has() and where_doesnt_have():
     * parent's key = foreign key. Polymorphic relations compare them as text.
     */
    public function add_exists_constraint(builder $query): void
    {
        $query->where_column($this->get_qualified_owner_key_name(), $this->get_qualified_foreign_key_name());
    }

    /**
     * Column of the main query used in where_has(), with the table name in front: the parent's key or,
     * in belongs_to, the foreign key.
     */
    public function get_qualified_parent_column(): string
    {
        return $this->get_qualified_owner_key_name();
    }

    /**
     * Is the related table the same as the parent's (an employee and their manager)? In that case,
     * "employees.id" inside the EXISTS would be the related row and not the parent.
     */
    public function reads_parent_table(): bool
    {
        return strcasecmp($this->query->get_table(), $this->parent->get_table()) === 0;
    }

    /** Must the parent's key be compared as text (polymorphic relations)? */
    public function compares_as_text(): bool
    {
        return false;
    }

    /**
     * Creates the related record. The values of $fixed (the foreign key, the polymorphic type) come from
     * the relation and not from a form, so they do not need to be in $fillable.
     */
    protected function create_related(array $attributes, array $fixed): model
    {
        $modelClass = $this->query->get_model_class();
        $related    = new $modelClass(array_diff_key($attributes, $fixed));

        if (!$related->force_fill($fixed)->save()) {
            throw new \RuntimeException("create(): o save() de {$modelClass} foi cancelado.");
        }

        return $related;
    }

    /**
     * Deletes the records of this relation, one by one.
     * In belongs_to and morph_to it does nothing: they point to the parent (the customer of an
     * order), which is not deleted this way.
     *
     * @param string|null $childRelation Relation of these records to delete first (optional).
     */
    public function drop(?string $childRelation = null): void
    {
        $records = $this->get();

        // has_one and morph_one return one record: put it in a list, like the others.
        if ($records instanceof model && ($this instanceof has_one || $this instanceof morph_one)) {
            $records = new collection([$records]);
        }

        if ($records instanceof collection) {
            $records->drop($childRelation);
        }
    }
}
