<?php

namespace MUCRM\engine\eloquent\concerns;

use MUCRM\engine\eloquent\relations\{belongs_to, belongs_to_many, collection, has_many, has_many_through, has_one, morph_many, morph_one, morph_to};

/**
 * Trait has_relationships
 *
 * Relations between models (has_one, has_many, belongs_to, belongs_to_many...): defines
 * them, loads them, and keeps the ones already loaded.
 */
trait has_relationships
{
    /**
     * One to many: a customer has many orders.
     *
     * @param string $related Model on the other side (order).
     * @param string|null $foreignKey Column in the other table that points to this model (customer_id).
     * @param string|null $localKey Column of this model it points to (default: the primary key).
     * @return has_many
     */
    protected function has_many($related, $foreignKey = null, $localKey = null): has_many
    {
        $instance   = new $related();
        $foreignKey = $foreignKey ?: $this->get_foreign_key();
        $localKey   = $localKey ?: $this->primaryKey;

        return new has_many($instance->new_query(), $this, $foreignKey, $localKey);
    }

    /**
     * The other side of has_one and has_many: an order belongs to a customer.
     *
     * @param string $related Model it belongs to (customer).
     * @param string|null $foreignKey Column in this table that points to it (customer_id).
     * @param string|null $ownerKey Column of the other model it points to (default: the primary key).
     * @return belongs_to
     */
    protected function belongs_to($related, $foreignKey = null, $ownerKey = null): belongs_to
    {
        $instance   = new $related();
        $foreignKey = $foreignKey ?: $instance->get_foreign_key();
        $ownerKey   = $ownerKey ?: $instance->primaryKey;

        return new belongs_to($instance->new_query(), $this, $foreignKey, $ownerKey);
    }

    /**
     * One to one: an employee has one address.
     *
     * @param string $related Model on the other side (address).
     * @param string|null $foreignKey Column in the other table that points to this model (employee_id).
     * @param string|null $localKey Column of this model it points to (default: the primary key).
     * @return has_one
     */
    protected function has_one($related, $foreignKey = null, $localKey = null): has_one
    {
        $instance   = new $related();
        $foreignKey = $foreignKey ?: $this->get_foreign_key();
        $localKey   = $localKey ?: $this->primaryKey;

        return new has_one($instance->new_query(), $this, $foreignKey, $localKey);
    }

    /**
     * Many to many, through a pivot table (a middle table with the keys of both sides).
     *
     * @param string $related Related model class.
     * @param string|null $table Pivot table name (null: made from the two names).
     * @param string|null $foreignPivotKey Column of the pivot table that points to this model.
     * @param string|null $relatedPivotKey Column of the pivot table that points to the other model.
     * @return belongs_to_many
     */
    protected function belongs_to_many($related, $table = null, $foreignPivotKey = null, $relatedPivotKey = null): belongs_to_many
    {
        $instance = new $related();

        $table = $table ?: $this->joining_table($related);

        $foreignPivotKey = $foreignPivotKey ?: $this->get_foreign_key();
        $relatedPivotKey = $relatedPivotKey ?: $instance->get_foreign_key();

        return new belongs_to_many(
            $instance->new_query(),
            $this,
            $table,
            $foreignPivotKey,
            $relatedPivotKey,
            $this->primaryKey,
            $instance->primaryKey
        );
    }

    /**
     * One to many through another model: department → employees → time_entries.
     *
     *   return $this->has_many_through(time_entry::class, employee::class);
     *
     * @param string      $related        Model at the end (time_entry).
     * @param string      $through        Middle model (employee).
     * @param string|null $firstKey       Column of the middle table that points to this model (default: department_id).
     * @param string|null $secondKey      Column of the last table that points to the middle one (default: employee_id).
     * @param string|null $localKey       This model's key (default: the primary key).
     * @param string|null $secondLocalKey Key of the middle model (default: its primary key).
     */
    protected function has_many_through($related, $through, $firstKey = null, $secondKey = null, $localKey = null, $secondLocalKey = null): has_many_through
    {
        $relatedInstance = new $related();
        $throughInstance = new $through();

        return new has_many_through(
            $relatedInstance->new_query(),
            $this,
            $throughInstance,
            $firstKey ?: $this->get_foreign_key(),
            $secondKey ?: $throughInstance->get_foreign_key(),
            $localKey ?: $this->primaryKey,
            $secondLocalKey ?: $throughInstance->primaryKey
        );
    }

    /**
     * One to many, for a table shared by several models: attachments, comments, or history of this model.
     *
     *   // The attachable_type column says which model it is, and attachable_id says which record.
     *   return $this->morph_many(attachment::class, 'attachable');
     *
     * @param string      $related  Related model (attachment).
     * @param string      $name     Start of the names of the two columns (attachable).
     * @param string|null $type     Type column (default: {name}_type).
     * @param string|null $id       Key column (default: {name}_id).
     * @param string|null $localKey This model's key (default: the primary key).
     */
    protected function morph_many($related, string $name, ?string $type = null, ?string $id = null, ?string $localKey = null): morph_many
    {
        $instance = new $related();

        return new morph_many($instance->new_query(), $this, $type ?: "{$name}_type", $id ?: "{$name}_id", $localKey ?: $this->primaryKey);
    }

    /**
     * Like morph_many(), but with only one record (an employee's photo, for example).
     */
    protected function morph_one($related, string $name, ?string $type = null, ?string $id = null, ?string $localKey = null): morph_one
    {
        $instance = new $related();

        return new morph_one($instance->new_query(), $this, $type ?: "{$name}_type", $id ?: "{$name}_id", $localKey ?: $this->primaryKey);
    }

    /**
     * The other side of morph_many() and morph_one(): the owner of the attachment, whatever its model.
     *
     *   public function attachable() { return $this->morph_to('attachable'); }
     *
     * @param string      $name     Name of the relation and start of the two column names (attachable).
     * @param string|null $type     Type column (default: {name}_type).
     * @param string|null $id       Key column (default: {name}_id).
     * @param string|null $ownerKey Key of the owner (default: the primary key of each model).
     */
    protected function morph_to(string $name, ?string $type = null, ?string $id = null, ?string $ownerKey = null): morph_to
    {
        return new morph_to($this, $name, $type ?: "{$name}_type", $id ?: "{$name}_id", $ownerKey);
    }

    /**
     * Loads relations on this model, even the ones already loaded.
     *
     * It always runs the query; use load_missing() to load only what is missing.
     * Like with(), it accepts paths with dots and functions with conditions:
     *   $user->load('orders', 'profile');
     *   $user->load(['orders' => fn ($q) => $q->where('status', 'paid'), 'orders.items']);
     *
     * Relations that do not exist on the model are ignored.
     *
     * @param array|string ...$relations Relations to load.
     * @return static
     */
    public function load($relations)
    {
        $relations = $this->only_defined_relations(is_string($relations) ? func_get_args() : (array) $relations);

        if (!empty($relations)) {
            $this->new_query()->load_relations([$this], $relations);
        }

        return $this;
    }

    /**
     * Loads only the relations that are not loaded on this model yet.
     * In a path with dots ('orders.items'), the orders already loaded are used
     * and only the rest is searched.
     *
     * @param array|string ...$relations
     * @return static
     */
    public function load_missing($relations)
    {
        $relations = $this->only_defined_relations(is_string($relations) ? func_get_args() : (array) $relations);

        (new collection([$this]))->load_missing($relations);

        return $this;
    }

    /**
     * Removes the names whose first part is not a method of the model.
     */
    protected function only_defined_relations(array $relations): array
    {
        $valid = [];

        foreach ($relations as $name => $constraint) {
            $path = is_int($name) ? (string) $constraint : (string) $name;
            $base = explode('.', $path, 2)[0];

            if ($base !== '' && method_exists($this, $base)) {
                if (is_int($name)) {
                    $valid[] = $constraint;
                } else {
                    $valid[$name] = $constraint;
                }
            }
        }

        return $valid;
    }

    /**
     * Removes the helper columns used to load relations (mucrm_eager_*), so they do not
     * appear in to_array()/JSON and are not saved.
     *
     * @internal
     * @return static
     */
    public function strip_eager_attributes()
    {
        foreach (array_keys($this->attributes) as $key) {
            if (str_starts_with((string) $key, 'mucrm_eager_')) {
                unset($this->attributes[$key], $this->original[$key]);
            }
        }

        return $this;
    }

    /**
     * Marks that this model came in a list, with other models. In debug mode, only those
     * models are not allowed to load a relation on access, because it would run one query per model.
     *
     * @internal
     * @return static
     */
    public function mark_batch_hydrated(bool $value = true)
    {
        $this->batchHydrated = $value;

        return $this;
    }

    /**
     * Did this model come in a list, with other models?
     */
    public function is_batch_hydrated(): bool
    {
        return $this->batchHydrated;
    }

    /**
     * Puts a value in a relation, as if it had been loaded.
     *
     * @param string $name  Relation name.
     * @param mixed  $value A model, a collection, or null.
     * @return static
     */
    public function set_relation(string $name, $value)
    {
        $this->relations[$name] = $value;

        return $this;
    }

    /**
     * Forgets a loaded relation (the next access runs the query again).
     *
     * @return static
     */
    public function unset_relation(string $name)
    {
        unset($this->relations[$name]);

        return $this;
    }

    /**
     * Is the relation already loaded (by with(), load(), or a previous access)?
     */
    public function relation_loaded(string $key): bool
    {
        return array_key_exists($key, $this->relations);
    }

    /**
     * @return array<string, mixed> Loaded relations, by name.
     */
    public function get_relations(): array
    {
        return $this->relations;
    }
}
