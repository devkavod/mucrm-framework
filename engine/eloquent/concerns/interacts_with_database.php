<?php

namespace MUCRM\engine\eloquent\concerns;

/**
 * Trait interacts_with_database
 *
 * Saves, updates, deletes and reloads the record of a model
 * (INSERT, UPDATE, DELETE and SELECT).
 *
 * Used only by {@see \MUCRM\engine\eloquent\model}. It needs
 * properties and methods that come from that class and from the other traits.
 *
 * Inherited from model:
 * @property mixed        $db            PDO instance of the database connection.
 * @property string       $table         Table mapped to this model.
 * @property string       $primaryKey    Primary key column name (default: 'id').
 * @property bool         $exists        Whether the row already exists in the database.
 * @property array        $attributes    Current model attributes (column values).
 * @property array        $original      Values when the record was loaded or saved, to know what changed.
 * @property array        $relations     Relations already loaded.
 * @property array        $fillable      Fields that fill() accepts.
 * @property bool         $timestamps    When true, manages created_at and updated_at automatically.
 * @property string       $createdAt     Creation column name (default: 'created_at').
 * @property string       $updatedAt     Update column name (default: 'updated_at').
 * @property bool         $suppressEvents When true, no events run during save().
 *
 * Inherited from model:
 * @method \MUCRM\engine\eloquent\builder new_base_query()      Returns a new query of this model.
 * @method bool   get_incrementing()                           Whether the primary key is auto-increment.
 * @method string get_table()                                  Returns the model's table name.
 * @method static \MUCRM\engine\eloquent\builder query()      Starts a new query.
 * @method static bool is_debug()                              Is debug mode on?
 * @method static \MUCRM\engine\eloquent\model|null find(mixed $value) Looks up by ID.
 *
 * Inherited from has_attributes:
 * @method array  get_dirty()                                  Returns the attributes that changed.
 * @method void   sync_original()                              Marks the current values as saved.
 * @method void   fill_attributes(array $attributes)           Fills in the allowed attributes.
 * @method mixed  cast_attribute(string $key, mixed $value)    Converts the value to the type in $casts.
 * @method static void boot_if_not_booted()                      Prepares the class the first time it is used.
 * @method mixed  fill(array $attributes)                     Fills in the allowed attributes and returns $this.
 *
 * Inherited from has_events:
 * @method bool|null fire_event(string $event)                 Runs the functions of an event (creating, updating...).
 */
trait interacts_with_database
{
    /**
     * Saves the model in the database.
     * If the record already exists, does an UPDATE with only the fields that changed.
     * If it is new, does an INSERT.
     *
     * @return bool
     * @throws \Exception When the primary key is missing on update.
     */
    public function save()
    {
        $builder = $this->new_base_query();

        static::boot_if_not_booted();

        $now = date('Y-m-d\TH:i:s');

        if ($this->timestamps) {
            if ($this->exists) {
                $this->attributes[$this->updatedAt] = $this->cast_attribute($this->updatedAt, $now);
            } else {
                $this->attributes[$this->createdAt] = $this->cast_attribute($this->createdAt, $now);
                $this->attributes[$this->updatedAt] = $this->cast_attribute($this->updatedAt, $now);
            }
        }

        if ($this->fire_event('saving') === false) {
            return false;
        }

        if ($this->exists) {

            if ($this->fire_event('updating') === false) {
                return false;
            }

            $dirty = $this->get_dirty();

            if (empty($dirty)) {
                return true;
            }

            $originalId = $this->original[$this->primaryKey]
                ?? $this->attributes[$this->primaryKey]
                ?? null;

            if (is_null($originalId)) {
                throw new \Exception("Primary key não encontrada.");
            }

            $result = $builder
                ->where($this->primaryKey, $originalId)
                ->update($this->attributes_for_database($dirty));

            if ($result) {
                $this->sync_original();
                $this->fire_event('updated');
            }

            $this->fire_event('saved');

        } else {

            if ($this->fire_event('creating') === false) {
                return false;
            }

            $values = $this->attributes_for_database($this->attributes);

            // Only ask for the generated key when the database generates it and the model does not
            // have one yet. With has_uuids, get_incrementing() returns false, because the UUID
            // was already created in the 'creating' event.
            $needsId = $this->get_incrementing()
                && ($this->attributes[$this->primaryKey] ?? null) === null
                && $values !== [];

            if ($needsId) {
                $id     = $builder->insert_get_id($values);
                $result = true;
            } else {
                $id     = null;
                $result = $builder->insert($values);
            }

            if ($result) {
                if ($id !== null) {
                    $this->attributes[$this->primaryKey] = $id;
                }

                $this->exists = true;
                $this->sync_original();

                $this->fire_event('created');
                $this->fire_event('saved');
            }
        }

        return $result ?? false;
    }

    /**
     * Changes the attributes and saves. Only for a record
     * that already exists ($exists = true).
     *
     * @param array $attributes New values (filtered by $fillable).
     * @return bool
     * @throws \Exception When the model does not exist in the database.
     */
    public function update(array $attributes)
    {
        if (!$this->exists) {
            throw new \Exception("MUCRM Error: Não é possível atualizar um model que não existe no banco.");
        }

        $this->fill_attributes($attributes);

        return $this->save();
    }

    /**
     * Deletes this record from the database.
     *
     * @return bool
     * @throws \Exception When the primary key is missing.
     */
    public function delete()
    {
        static::boot_if_not_booted();

        if ($this->fire_event('deleting') === false) {
            return false;
        }

        $id = $this->{$this->primaryKey} ?? null;

        if (!$id) {
            throw new \Exception("Primary key não encontrada.");
        }

        $builder = $this->new_base_query();
        $result  = $builder->destroy($id);

        if ($result) {
            $this->exists = false;
            $this->fire_event('deleted');
        }

        $this->relations  = [];
        $this->attributes = [];
        $this->exists     = false;

        return $result;
    }

    /**
     * Reads the values of this record from the database again.
     *
     * @return static
     * @throws \Exception
     */
    public function refresh()
    {
        if (!$this->exists) {
            return $this;
        }

        $fresh = $this->new_query()->find($this->{$this->primaryKey});

        if (!$fresh) {
            $this->exists = false;

            throw new \Exception("Registro não existe mais no banco.");
        }

        $this->attributes = $fresh->attributes;
        $this->original   = $fresh->original;
        $this->relations  = [];

        return $this;
    }

    /**
     * Returns a copy of the model that is not saved yet and has no primary key.
     *
     * @return static
     */
    public function replicate()
    {
        $attributes = array_diff_key($this->attributes, $this->computed);
        unset($attributes[$this->primaryKey]);

        // The values come from a record and not from a form, so $fillable is not checked.
        return (new static())->force_fill($attributes);
    }

    /**
     * Does nothing, because find() always reads the database. It exists for the code that calls it.
     */
    public static function flush_model_cache(): void
    {
    }

    /**
     * Saves the model without running the events (saving, saved, and so on).
     *
     * @return bool
     * @throws \Exception
     */
    public function save_quietly()
    {
        $this->suppressEvents = true;

        try {
            return $this->save();
        } finally {
            $this->suppressEvents = false;
        }
    }

}
