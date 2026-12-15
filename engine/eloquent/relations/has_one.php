<?php

namespace MUCRM\engine\eloquent\relations;

use MUCRM\engine\eloquent\{builder, model};

/**
 * Strict one-to-one relation.
 * A user has one profile.
 */
class has_one extends relation
{
    /**
     * Calls the parent constructor and applies constraints when the parent
     * already has its local key loaded.
     *
     * @param builder $query Builder for the related model.
     * @param model $parent Parent instance the relation was defined on.
     * @param string $foreignKey Foreign key column on the related table.
     * @param string $localKey Local key column on the parent table.
     */
    public function __construct(builder $query, model $parent, string $foreignKey, string $localKey)
    {
        parent::__construct($query, $parent, $foreignKey, $localKey);

        // get_attribute avoids triggering lazy loading by accident.
        // Constraints run only when the value is already there.
        if ($this->parent->get_attribute($this->localKey) !== null) {
            $this->add_constraints();
        } else {
            // Parent with no key: no rows. (The old where(fk, '=', '0') matched rows whose FK was '0'.)
            $this->constrain_to_nothing();
        }
    }

    /**
     * Qualified owner key.
     *
     * @return string Local key qualified with the parent table.
     */
    public function get_qualified_owner_key_name(): string
    {
        return $this->parent->get_table() . '.' . $this->localKey;
    }

    /**
     * Qualified foreign key.
     *
     * @return string Foreign key qualified with the related table.
     */
    public function get_qualified_foreign_key_name(): string
    {
        return $this->query->get_table() . '.' . $this->foreignKey;
    }

    /**
     * Default lookup for lazy loading.
     *
     * Filters the query by this relation's local key.
     */
    public function add_constraints(): void
    {
        $value = $this->parent->get_attribute($this->localKey);

        if ($value !== null) {
            $this->query->where($this->foreignKey, '=', $value);
        }
    }

    /**
     * Eager-loading constraints.
     *
     * Collects the local keys of the parent models and loads them in one IN query.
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
     * Runs the related query and returns a single model.
     *
     * @return model|null The related model, or null.
     */
    public function get()
    {
        return $this->query->first();
    }

    /**
     * Creates the related model through model::create(), so the full lifecycle
     * runs (trait boot, creating/created events, UUID, and so on).
     *
     * @param array $attributes Attributes to persist.
     * @return model The new related model.
     */
    public function create(array $attributes)
    {
        $attributes[$this->foreignKey] = $this->parent->get_attribute($this->localKey);

        $modelClass = $this->query->get_model_class();

        return $modelClass::create($attributes);
    }

    /**
     * Updates the related row.
     *
     * @param array $attributes Columns to change.
     * @return bool True when the update succeeds.
     */
    public function update(array $attributes)
    {
        return $this->query->update($attributes);
    }

    /**
     * Deletes the related record.
     *
     * @return bool True when the delete succeeds.
     */
    public function delete()
    {
        return $this->query->destroy();
    }
}
