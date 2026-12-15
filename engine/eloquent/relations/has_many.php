<?php

namespace MUCRM\engine\eloquent\relations;

use MUCRM\engine\eloquent\{builder, model};

/**
 * One-to-many relation.
 * A post has many comments.
 */
class has_many extends relation
{
    /**
     * Calls the base constructor and applies constraints when the parent
     * already has its local key set.
     *
     * @param builder $query Query builder for the related model.
     * @param model $parent Parent model of the relation.
     * @param string $foreignKey Foreign key on the child table.
     * @param string $localKey Primary or local key on the parent.
     */
    public function __construct(builder $query, model $parent, string $foreignKey, string $localKey)
    {
        parent::__construct($query, $parent, $foreignKey, $localKey);

        if ($this->parent->get_attribute($this->localKey) !== null) {
            $this->add_constraints();
        } else {
            // Parent with no key (a new model, for example): no rows. Without this
            // the query had no WHERE and returned the whole table.
            $this->constrain_to_nothing();
        }
    }

    /**
     * Foreign key qualified with the child table.
     *
     * @return string Example: 'comments.post_id'
     */
    public function get_qualified_foreign_key_name(): string
    {
        return $this->query->get_table() . '.' . $this->foreignKey;
    }

    /**
     * Owner (local) key qualified with the parent table.
     *
     * @return string Example: 'posts.id'
     */
    public function get_qualified_owner_key_name(): string
    {
        return $this->parent->get_table() . '.' . $this->localKey;
    }

    /**
     * Main WHERE for the relation.
     *
     * Keeps child rows whose foreign key matches the current parent's local key.
     * If the parent has no value (a freshly created model, for example), the
     * query matches nothing.
     */
    public function add_constraints(): void
    {
        $value = $this->parent->{$this->localKey} ?? null;

        if ($value !== null) {
            $this->query->where($this->foreignKey, '=', $value);
        } else {
            $this->constrain_to_nothing();
        }
    }

    /**
     * WHERE IN used by eager loading to avoid N+1 queries.
     *
     * Collects the local keys of the given parents and adds one WHERE IN
     * on the related query.
     *
     * @param array<int, model> $models Parent models.
     */
    public function add_eager_constraints(array $models): void
    {
        $keys = $this->get_eager_keys($models);

        if (empty($keys)) {
            $this->constrain_to_nothing();

            return;
        }

        $this->query->where_in($this->get_eager_match_column(), $keys);
    }

    /**
     * Foreign key on the related table (table.foreign_key).
     */
    public function get_eager_match_column(): string
    {
        return $this->query->get_table() . '.' . $this->foreignKey;
    }

    /**
     * Local key value of the parent model.
     */
    public function get_eager_parent_key(model $model): mixed
    {
        return $this->raw_attribute($model, $this->localKey);
    }

    /**
     * Always true: the relation returns a collection.
     */
    public function is_eager_many(): bool
    {
        return true;
    }

    /**
     * Runs the relation query and returns the matching records.
     *
     * @return array<int, model> Related child models.
     */
    public function get()
    {
        return $this->query->get();
    }

    /**
     * Creates a related record and fills the foreign key.
     *
     * The child is created through model::create() so the full lifecycle runs
     * (trait boot, creating/created events, UUID, and so on).
     *
     * @param array $attributes Attributes for the new child.
     * @return model The new persisted model.
     */
    public function create(array $attributes)
    {
        $attributes[$this->foreignKey] = $this->parent->{$this->localKey};

        $modelClass = $this->query->get_model_class();

        return $modelClass::create($attributes);
    }

    /**
     * Updates the related records in bulk.
     *
     * Example: `$post->comments()->update(['active' => 0]);`
     *
     * @param array $attributes Columns and values to update.
     * @return bool True when the update succeeds, false otherwise.
     */
    public function update(array $attributes)
    {
        return $this->query->update($attributes);
    }

    /**
     * Deletes every record attached to this relation.
     *
     * Example: `$post->comments()->delete();`
     *
     * @return bool True when the delete succeeds, false otherwise.
     */
    public function delete()
    {
        return $this->query->destroy();
    }
}
