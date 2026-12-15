<?php

namespace MUCRM\engine\eloquent\relations;

use MUCRM\engine\eloquent\{builder, model};

/**
 * Belongs-to relation (the inverse of has_one / has_many).
 * A comment belongs to a post.
 */
class belongs_to extends relation
{
    /**
     * Calls the base constructor and applies constraints when the child
     * model's foreign key is already set.
     *
     * @param builder $query Query builder for the parent model.
     * @param model $parent Child model that holds the foreign key.
     * @param string $foreignKey Foreign key on the child table.
     * @param string $localKey Primary key of the owner (parent).
     */
    public function __construct(builder $query, model $parent, string $foreignKey, string $localKey)
    {
        parent::__construct($query, $parent, $foreignKey, $localKey);

        // Apply the filter when the value is set.
        if ($this->parent->get_attribute($this->foreignKey) !== null) {
            $this->add_constraints();
        } else {
            // Null FK: no rows. Without this the query had no WHERE and
            // returned whatever row happened to be first.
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
        return $this->parent->get_table() . '.' . $this->foreignKey;
    }

    /**
     * Owner key qualified with the parent table.
     *
     * @return string Example: 'posts.id'
     */
    public function get_qualified_owner_key_name(): string
    {
        return $this->query->get_table() . '.' . $this->localKey;
    }

    /**
     * Constraints for lazy loading.
     *
     * WHERE the related model's local key matches this foreign key. A null
     * foreign key matches nothing.
     */
    public function add_constraints(): void
    {
        $foreignKeyValue = $this->parent->get_attribute($this->foreignKey);

        if ($foreignKeyValue !== null) {
            $this->query->where($this->localKey, '=', $foreignKeyValue);
        } else {
            $this->constrain_to_nothing();
        }
    }

    /**
     * Eager-loading constraints.
     *
     * Collects the distinct foreign keys and loads the parents with one WHERE IN.
     *
     * @param array<int, model> $models Child models that will receive the parent.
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
     * Related model's key (table.local_key).
     */
    public function get_eager_match_column(): string
    {
        return $this->query->get_table() . '.' . $this->localKey;
    }

    /**
     * Foreign key value on the model that declares the relation.
     */
    public function get_eager_parent_key(model $model): mixed
    {
        return $this->raw_attribute($model, $this->foreignKey);
    }

    /**
     * The related parent, or null.
     *
     * belongs_to points at one record at most, so this returns the first match.
     *
     * @return model|null The parent model, or null when none is found.
     */
    public function get()
    {
        return $this->query->first();
    }

    /**
     * Creates the parent and links it.
     *
     * Persists the related model through model::create() so the full lifecycle
     * runs (trait boot, creating/created events, UUID, and so on), then updates
     * this model's foreign key.
     *
     * @param array $attributes Attributes for the new related model.
     * @return model The new related model.
     */
    public function create(array $attributes)
    {
        $modelClass   = $this->query->get_model_class();
        $relatedModel = $modelClass::create($attributes);
        $relatedId    = $relatedModel->{$this->localKey};

        $fk = str_contains($this->foreignKey, '.')
            ? explode('.', $this->foreignKey)[1]
            : $this->foreignKey;

        $this->parent->{$fk} = $relatedId;
        $this->parent->save();

        return $relatedModel;
    }

    /**
     * Updates the related models.
     *
     * @param array $attributes Columns to change on the related model.
     * @return bool True on success, false on failure.
     */
    public function update(array $attributes)
    {
        return $this->query->update($attributes);
    }

    /**
     * Clears the local foreign key, saves, then deletes the related model.
     *
     * @return bool True on success, false if the delete fails.
     */
    public function delete()
    {
        $fk = str_contains($this->foreignKey, '.')
            ? explode('.', $this->foreignKey)[1]
            : $this->foreignKey;

        $this->parent->{$fk} = null;
        $this->parent->save();

        return $this->query->destroy();
    }
}
