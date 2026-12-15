<?php

namespace MUCRM\engine\eloquent\concerns;

use MUCRM\engine\eloquent\relations\{belongs_to, belongs_to_many, collection, has_many, has_many_through, has_one, morph_many, morph_one, morph_to};

/**
 * Trait has_relationships
 *
 * Defines and manages Eloquent relationships (has_one, has_many, belongs_to, belongs_to_many),
 * including lazy loading and the state of relations already loaded.
 */
trait has_relationships
{
    /**
     * Defines a one-to-many relation.
     *
     * @param string $related Related model class.
     * @param string|null $foreignKey Foreign key on the child table.
     * @param string|null $localKey Local key on the parent table.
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
     * Defines a belongs-to relation (the inverse of has_one/has_many).
     *
     * @param string $related Parent model class.
     * @param string|null $foreignKey Foreign key on the current table.
     * @param string|null $ownerKey Primary key on the parent table.
     * @return belongs_to
     */
    protected function belongs_to($related, $foreignKey = null, $ownerKey = null): belongs_to
    {
        $instance   = new $related();
        $foreignKey = $foreignKey ?: $this->get_foreign_key();
        $ownerKey   = $ownerKey ?: $instance->primaryKey;

        return new belongs_to($instance->new_query(), $this, $foreignKey, $ownerKey);
    }

    /**
     * Defines a one-to-one relation.
     *
     * @param string $related Related model class.
     * @param string|null $foreignKey Foreign key on the child table.
     * @param string|null $localKey Local key on the parent table.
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
     * Defines a many-to-many relation through a pivot table.
     *
     * @param string $related Related model class.
     * @param string|null $table Pivot table name (generated when null).
     * @param string|null $foreignPivotKey This model's key on the pivot table.
     * @param string|null $relatedPivotKey The related model's key on the pivot table.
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
     * Loads (or reloads) relations on the model.
     *
     * Always hits the database — use load_missing() to load only what is missing.
     * Accepts nested paths and closures, like with():
     *   $user->load('orders', 'profile');
     *   $user->load(['orders' => fn ($q) => $q->where('status', 'paid'), 'orders.items']);
     *
     * Relations that do not exist on the model are ignored (historical behavior).
     *
     * @param array|string ...$relations Relations to load.
     * @return static
     */
    /**
     * Has-many-through: department → employees → time_entries.
     *
     *   return $this->has_many_through(time_entry::class, employee::class);
     *
     * @param string      $related        Far model (time_entry).
     * @param string      $through        Middle model (employee).
     * @param string|null $firstKey       Key on the middle table that points at this model (default: department_id).
     * @param string|null $secondKey      Key on the far table that points at the middle one (default: employee_id).
     * @param string|null $localKey       This model's key (default: the primary key).
     * @param string|null $secondLocalKey Middle model's key (default: the middle primary key).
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
     * One-to-many polymorphic: attachments, comments, or history of this model.
     *
     *   return $this->morph_many(attachment::class, 'attachable');   // attachable_type + attachable_id
     *
     * @param string      $related  Related model (attachment).
     * @param string      $name     Column prefix (attachable).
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
     * One-to-one polymorphic (an employee's photo, for example).
     */
    protected function morph_one($related, string $name, ?string $type = null, ?string $id = null, ?string $localKey = null): morph_one
    {
        $instance = new $related();

        return new morph_one($instance->new_query(), $this, $type ?: "{$name}_type", $id ?: "{$name}_id", $localKey ?: $this->primaryKey);
    }

    /**
     * Inverse side of a polymorphic relation: the owner of the attachment, of any type.
     *
     *   public function attachable() { return $this->morph_to('attachable'); }
     *
     * @param string      $name     Relation name and column prefix (attachable).
     * @param string|null $type     Type column (default: {name}_type).
     * @param string|null $id       Key column (default: {name}_id).
     * @param string|null $ownerKey Owner key (default: each type's primary key).
     */
    protected function morph_to(string $name, ?string $type = null, ?string $id = null, ?string $ownerKey = null): morph_to
    {
        return new morph_to($this, $name, $type ?: "{$name}_type", $id ?: "{$name}_id", $ownerKey);
    }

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
     * On nested paths ('orders.items'), it reuses the first level already
     * loaded and loads only the rest.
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
     * Drops entries whose first segment is not a method on the model.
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
     * Removes the eager-loading match columns (mucrm_eager_*) so they do not
     * show up in to_array()/JSON and are not saved.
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
     * Marks the model as hydrated from a query that returned more than one row.
     * In debug mode, lazy loading is blocked only on those models (N+1 risk).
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
     * True when the model came from a query that returned more than one row.
     */
    public function is_batch_hydrated(): bool
    {
        return $this->batchHydrated;
    }

    /**
     * Sets the value of an already loaded relation by hand.
     *
     * @param string $name  Relation name.
     * @param mixed  $value model, collection, or null.
     * @return static
     */
    public function set_relation(string $name, $value)
    {
        $this->relations[$name] = $value;

        return $this;
    }

    /**
     * Drops a loaded relation (the next access queries the database again).
     *
     * @return static
     */
    public function unset_relation(string $name)
    {
        unset($this->relations[$name]);

        return $this;
    }

    /**
     * Whether the relation is already loaded (by with(), load(), or an earlier access).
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
