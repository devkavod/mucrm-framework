<?php

namespace MUCRM\engine\eloquent\concerns;

/**
 * Trait interacts_with_database
 *
 * Active Record persistence on the model instance: INSERT, UPDATE, DELETE,
 * attribute refresh, and a per-request in-memory cache.
 *
 * Used only by {@see \MUCRM\engine\eloquent\model}. It depends on
 * properties and methods supplied by the base class and the other traits.
 *
 * Inherited from model:
 * @property mixed        $db            PDO instance of the database connection.
 * @property string       $table         Table mapped to this model.
 * @property string       $primaryKey    Primary key column name (default: 'id').
 * @property bool         $exists        Whether the row already exists in the database.
 * @property array        $attributes    Current model attributes (column values).
 * @property array        $original      Snapshot of the original attributes (for dirty tracking).
 * @property array        $relations     Relations already loaded in memory (local cache).
 * @property array        $fillable      Fields allowed for mass assignment.
 * @property bool         $timestamps    When true, manages created_at and updated_at automatically.
 * @property string       $createdAt     Creation column name (default: 'created_at').
 * @property string       $updatedAt     Update column name (default: 'updated_at').
 * @property bool         $suppressEvents When true, suppresses events during save().
 *
 * Static properties inherited from model:
 * @property-static array $modelCache    Static model cache by ID, indexed by class.
 * @property-static int   $cacheTTL      Cache lifetime in seconds (default: 60).
 *
 * Inherited from model:
 * @method \MUCRM\engine\eloquent\builder new_base_query()      Returns a new query builder for this model.
 * @method bool   get_incrementing()                           Whether the primary key is auto-increment.
 * @method string get_table()                                  Returns the model's table name.
 * @method static \MUCRM\engine\eloquent\builder query()      Starts a new static query.
 * @method static bool is_debug()                              Whether debug/strict mode is on.
 * @method static \MUCRM\engine\eloquent\model|null find(mixed $value) Looks up by ID, with cache.
 *
 * Inherited from has_attributes:
 * @method array  get_dirty()                                  Returns attributes changed since the last sync.
 * @method void   sync_original()                              Syncs the snapshot of original attributes.
 * @method void   fill_attributes(array $attributes)           Fills attributes, honoring fillable/guarded.
 * @method mixed  cast_attribute(string $key, mixed $value)    Casts the attribute value.
 * @method static void boot_if_not_booted()                      Boots the model if it has not been booted yet.
 * @method mixed  fill(array $attributes)                     Fills via mass assignment and returns $this.
 *
 * Inherited from has_events:
 * @method bool|null fire_event(string $event)                 Fires a model event (creating, updating, and so on).
 */
trait interacts_with_database
{
    /**
     * Persists the model to the database.
     * If it already exists, runs UPDATE (changed fields only).
     * If it is new, runs INSERT.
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
                $this->attributes[$this->updatedAt] = $now;
            } else {
                $this->attributes[$this->createdAt] = $now;
                $this->attributes[$this->updatedAt] = $now;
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

            $result = $builder->insert($this->attributes_for_database($this->attributes));

            if ($result) {
                // Only ask for lastInsertId when the model uses auto-increment.
                // When has_uuids is on, get_incrementing() returns false,
                // and the UUID was already set by the 'creating' event.
                if ($this->get_incrementing()) {
                    $id = $this->db->lastInsertId();

                    if ($id) {
                        $this->attributes[$this->primaryKey] = $id;
                    }
                }

                $this->exists = true;
                $this->sync_original();

                $this->fire_event('created');
                $this->fire_event('saved');
            }
        }

        if (isset($this->attributes[$this->primaryKey])) {
            static::set_cache($this->attributes[$this->primaryKey], $this);
        }

        return $result ?? false;
    }

    /**
     * Updates the model's attributes and saves them.
     * Only works on models that already exist ($exists = true).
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
     * Deletes the current model instance from the database.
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

        static::forget_cache($id);

        $this->relations  = [];
        $this->attributes = [];
        $this->exists     = false;

        return $result;
    }

    /**
     * Reloads the model's current attributes straight from the database.
     *
     * @return static
     * @throws \Exception
     */
    public function refresh()
    {
        if (!$this->exists) {
            return $this;
        }

        $fresh = static::find($this->{$this->primaryKey});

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
     * Clones the model into a new unsaved instance, dropping the primary key.
     *
     * @return static
     */
    public function replicate()
    {
        $attributes = $this->attributes;
        unset($attributes[$this->primaryKey]);

        return new static($attributes);
    }

    /**
     * In-memory cache key for an ID. A text UUID is case-insensitive
     * (SQL Server returns UNIQUEIDENTIFIER in uppercase): find('abc...') and the
     * same row read back as 'ABC...' share one cache entry.
     */
    protected static function cache_key($id): string|int
    {
        if (\MUCRM\engine\support\str::is_uuid($id)) {
            return strtolower($id);
        }

        return is_int($id) ? $id : (string) $id;
    }

    /**
     * Stores the model in the in-memory cache.
     *
     * @param mixed $id The model's primary ID.
     * @param static $model The model instance.
     */
    protected static function set_cache($id, $model): void
    {
        if (static::is_debug()) {
            return;
        }

        static::$modelCache[static::class][static::cache_key($id)] = [
            'data'       => clone $model,
            'expires_at' => time() + static::$cacheTTL,
        ];
    }

    /**
     * Reads a model from the in-memory cache, when the entry is still valid.
     *
     * @param mixed $id The model's primary ID.
     * @return static|null
     */
    protected static function get_cache($id)
    {
        if (static::is_debug()) {
            return null;
        }

        $cache = static::$modelCache[static::class][static::cache_key($id)] ?? null;

        if (!$cache) {
            return null;
        }

        if ($cache['expires_at'] < time()) {
            unset(static::$modelCache[static::class][static::cache_key($id)]);

            return null;
        }

        return $cache['data'];
    }

    /**
     * Empties the find() in-memory cache (every model). Useful in a long-running
     * worker and between tests.
     */
    public static function flush_model_cache(): void
    {
        static::$modelCache = [];
    }

    /**
     * Removes one model from the in-memory cache.
     *
     * @param mixed $id The model's primary ID.
     */
    protected static function forget_cache($id): void
    {
        unset(static::$modelCache[static::class][static::cache_key($id)]);
    }

    /**
     * Saves the model without firing events (saving, saved, and so on).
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
