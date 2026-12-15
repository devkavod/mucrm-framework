<?php

namespace MUCRM\engine\eloquent;

use JsonSerializable;
use MUCRM\engine\eloquent\concerns\{has_attributes, has_events, has_relationships, interacts_with_database};
use MUCRM\engine\eloquent\relations\relation;

/**
 * ORM base class (Active Record): each instance is one row of the table.
 *
 * Brings together the traits for attributes and casts, relations, persistence, and events.
 * Application models extend MUCRM\engine\database\schema, which extends this class.
 */
abstract class model implements JsonSerializable
{
    use has_attributes;
    use has_relationships;
    use interacts_with_database;
    use has_events;

    /**
     * Whether global strict mode is on.
     */
    protected static bool $globalStrictMode = false;

    /**
     * Whether lazy loading is turned off globally.
     */
    protected static bool $globalPreventLazyLoading = false;

    /**
     * Global scopes by class: [class][name] => callable(builder).
     *
     * @var array<string, array<string, callable>>
     */
    protected static array $globalScopes = [];

    /**
     * Polymorphic aliases: 'customer' => customer::class. The alias is what
     * goes into the *_type column; without one, the class name is stored.
     *
     * @var array<string, string>
     */
    protected static array $morphMap = [];

    /**
     * Tempo de vida do cache em segundos.
     */
    protected static int $cacheTTL = 60;

    /**
     * Whether model events are suppressed during operations.
     */
    protected bool $suppressEvents = false;

    /**
     * Whether lazy loading is turned off for this instance.
     */
    protected bool $preventLazyLoading = false;

    /**
     * Whether the model was hydrated from a query that returned more than one row.
     * The global lazy-loading block (debug mode) applies only to those models,
     * which are the ones that cause N+1 inside loops.
     */
    protected bool $batchHydrated = false;

    /**
     * Whether strict attribute checking is on.
     */
    protected bool $strictAttributes = false;

    /**
     * Static in-memory cache of models.
     */
    protected static array $modelCache = [];

    /**
     * Whether the model manages timestamps automatically (created_at and updated_at).
     */
    protected bool $timestamps = true;

    /**
     * Name of the creation-date column.
     */
    protected string $createdAt = 'created_at';

    /**
     * Name of the update-date column.
     */
    protected string $updatedAt = 'updated_at';

    /**
     * Current JSON serialization depth.
     */
    protected int $serializationDepth = 0;

    /**
     * Maximum serialization depth (to_array/JSON) of nested relations.
     * Cycles (A → B → A) are already broken by the visited-set; this
     * limit is only a safeguard. (It used to be 3, but a bug kept it from applying to
     * relations — 10 keeps what was already being serialized.)
     */
    protected int $maxDepth = 10;

    /**
     * Event callbacks registered for the models.
     */
    protected static array $events = [];

    /**
     * Model classes that have already been booted.
     */
    protected static array $bootedModels = [];

    /**
     * Attributes that are not mass-assignable. '*' blocks everything by default.
     */
    protected array $guarded = ['*'];

    /**
     * Whether local strict mode is on for fillable fields.
     */
    protected bool $strict = false;

    /**
     * Current attributes of the model.
     */
    protected array $attributes = [];

    /**
     * Relations already loaded (in-memory cache).
     */
    protected array $relations = [];

    /**
     * Snapshot of the original attributes (for dirty tracking).
     */
    protected array $original = [];

    /**
     * Table name in the database.
     */
    protected string $table;

    /**
     * Primary key column name.
     */
    protected string $primaryKey = 'id';

    /**
     * Database connection instance.
     * @var mixed
     */
    protected $db;

    /**
     * Named connection (system.database.connections); null uses the default.
     *
     *   class erp_customer extends model
     *   {
     *       protected ?string $connection = 'erp';
     *       protected string $table = 'TB_CLIENTES';
     *   }
     *
     * Relations between models on different connections work as separate
     * queries (with/load); where_has and join across databases do not.
     */
    protected ?string $connection = null;

    /**
     * The model's factory, when it is not in the usual place (database/factories/{model}_factory.php
     * or app/modules/{module}/factories/{model}_factory.php).
     *
     * @var class-string<\MUCRM\engine\database\factories\factory>|null
     */
    protected static ?string $factory = null;

    /**
     * Whether the model already exists in the database.
     */
    public bool $exists = false;

    /**
     * Fields that may be filled via mass assignment.
     * @var array
     */
    protected $fillable = [];

    /**
     * Type casts for attributes (e.g. ['active' => 'boolean']).
     * @var array
     */
    protected $casts = [];

    /**
     * Fields hidden from serialization (to_array/JSON).
     * @var array
     */
    protected $hidden = [];

    /**
     * Model constructor.
     *
     * @param array $attributes Attributes.
     * @param bool $exists Whether the row already exists.
     */
    public function __construct(array $attributes = [], bool $exists = false)
    {
        $this->db     = $this->resolve_connection();
        $this->exists = $exists;

        if ($exists) {
            // Coming from the database: load everything as-is and only apply the cast
            foreach ($attributes as $key => $value) {
                $castedValue            = $this->cast_attribute($key, $value, true);
                $this->attributes[$key] = $castedValue;
                $this->original[$key]   = $castedValue;
            }
        } else {
            if (empty($this->fillable) && $this->strict) {
                throw new \Exception("Fillable não definido no model.");
            }

            $this->fill_attributes($attributes);
        }
    }

    /**
     * Turns global strict mode on or off (attributes and lazy loading).
     *
     * @param bool $enabled
     */
    public static function strict_mode(bool $enabled = true): void
    {
        static::$globalStrictMode         = $enabled;
        static::$globalPreventLazyLoading = $enabled;
    }

    /**
     * Creates and returns a new query builder configured for this model.
     *
     * @return builder
     */
    protected function new_base_query(): builder
    {
        return (new builder($this->db, $this->get_table(), static::class))
            ->set_primary_key($this->primaryKey);
    }

    /**
     * This model's connection: the default comes from the container (tests swap it there); a
     * named one comes from connection::get_instance($name).
     */
    protected function resolve_connection(): mixed
    {
        if ($this->connection === null || \MUCRM\engine\database\connection::canonical_name($this->connection) === 'default') {
            return container::get('db');
        }

        return \MUCRM\engine\database\connection::get_instance($this->connection);
    }

    /** The model's connection name (null = the default). */
    public function get_connection_name(): ?string
    {
        return $this->connection;
    }

    /**
     * Returns the table.
     *
     * @return string
     */
    public function get_table()
    {
        if (!isset($this->table)) {
            $class = basename(str_replace('\\', '/', get_class($this)));

            return strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $class)) . 's';
        }

        return $this->table;
    }

    /**
     * Returns the primary key column name.
     * @return string
     */
    public function get_primary_key()
    {
        return $this->primaryKey;
    }

    /**
     * Alias of get_primary_key(). Returns the primary key column name.
     * Compatible with traits such as has_uuids.
     *
     * @return string
     */
    public function get_key_name(): string
    {
        return $this->primaryKey;
    }

    /**
     * Whether the primary key uses auto-increment.
     * Traits such as has_uuids may override this.
     *
     * @return bool
     */
    public function get_incrementing(): bool
    {
        return true;
    }

    /**
     * Returns the primary key type.
     * Traits such as has_uuids may override this.
     *
     * @return string
     */
    public function get_key_type(): string
    {
        return 'int';
    }

    /**
     * Forwards static method calls to the query builder.
     *
     * @param string $method Method name (where, find, and so on).
     * @param array $parameters Arguments that were passed.
     * @return mixed The builder, or the query result.
     */
    public static function __callStatic(string $method, array $parameters)
    {
        return (new static())->new_query()->$method(...$parameters);
    }

    /**
     * Whether an attribute exists on the model.
     *
     * @param string $key Attribute name.
     * @return bool
     */
    public function __isset(string $key): bool
    {
        if (isset($this->attributes[$key])) {
            return true;
        }

        // Relation already loaded: isset/empty reflect the real value (null = it does not exist).
        if (array_key_exists($key, $this->relations)) {
            return $this->relations[$key] !== null;
        }

        // Relation not loaded yet: load it (same rules as property access).
        // If lazy loading is blocked, isset()/?? just return false (no exception).
        if ($this->is_relation_method($key)) {
            if ($this->lazy_loading_blocked($key)) {
                return false;
            }

            return $this->__get($key) !== null;
        }

        return false;
    }

    /**
     * The N+1 guard:
     *  - $preventLazyLoading on the model: always blocks (an explicit model option);
     *  - debug mode (global): blocks only models that came from queries with several
     *    results. A single model (find, first, auth(), load) loads freely.
     * Relations listed in $allowLazy are never blocked.
     */
    protected function lazy_loading_blocked(string $key): bool
    {
        $blocked = $this->preventLazyLoading
            || (static::$globalPreventLazyLoading && $this->batchHydrated);

        return $blocked && !in_array($key, $this->allowLazy ?? [], true);
    }

    /**
     * True when $key is a public method, with no required parameters, declared on the
     * concrete model (not on the engine base) and returning a relation.
     */
    protected function is_relation_method(string $key): bool
    {
        if (!method_exists($this, $key)) {
            return false;
        }

        $method = new \ReflectionMethod($this, $key);

        if (
            !$method->isPublic()
            || $method->isStatic()
            || $method->getNumberOfRequiredParameters() > 0
            || $method->getDeclaringClass()->getName() === self::class
            || !$method->getDeclaringClass()->isSubclassOf(self::class)
        ) {
            return false;
        }

        // Methods from the engine traits (load, to_array, save...) are not relations.
        $file = str_replace('\\', '/', (string) $method->getFileName());

        // This file's folder (engine/eloquent), under app/engine or vendor/.
        if (str_starts_with($file, str_replace('\\', '/', __DIR__) . '/')) {
            return false;
        }

        return $this->$key() instanceof relation;
    }

    /**
     * Updates the model in the database without firing events.
     *
     * @param array $attributes Attributes to update.
     * @return static
     */
    public function update_quietly(array $attributes)
    {
        $this->fill($attributes)->save_quietly();

        return $this;
    }

    /**
     * Whether an attribute is allowed for mass assignment (fillable).
     *
     * @param string $key Attribute name.
     * @return bool
     */
    public function is_fillable(string $key): bool
    {
        return in_array($key, $this->fillable);
    }

    /**
     * Whether an attribute is protected from mass assignment (guarded).
     *
     * @param string $key Attribute name.
     * @return bool
     */
    public function is_guarded(string $key): bool
    {
        return in_array('*', $this->guarded) || in_array($key, $this->guarded);
    }

    /**
     * Gets an attribute of the model.
     *
     * @param string $key Attribute name.
     * @return mixed
     * @throws \Exception
     */
    public function get_attribute(string $key)
    {
        return $this->__get($key);
    }

    /**
     * Builds the pivot table name by joining the two model names in alphabetical order.
     * E.g. Project + Employee = employee_project
     *
     * @param string $related Related model class.
     * @return string
     */
    protected function joining_table(string $related): string
    {
        $baseShort    = basename(str_replace('\\', '/', get_class($this)));
        $relatedShort = basename(str_replace('\\', '/', $related));

        $models = [
            strtolower($baseShort),
            strtolower($relatedShort),
        ];

        sort($models);

        return implode('_', $models);
    }

    /**
     * Date columns the model fills itself ([created, updated]), or null
     * when $timestamps is off. Used by the builder's upsert().
     *
     * @return array{0: string, 1: string}|null
     */
    public function timestamp_columns(): ?array
    {
        return $this->timestamps ? [$this->createdAt, $this->updatedAt] : null;
    }

    /**
     * Creates a new builder for this model.
     *
     * @return builder
     */
    public function new_query(): builder
    {
        return $this->new_base_query()->with_global_scopes(static::get_global_scopes());
    }

    /**
     * Registers a global scope: the condition is added to every query of the model.
     * Call it from the model's booted():
     *
     *   protected static function booted(): void
     *   {
     *       static::add_global_scope('company', fn (builder $q) => $q->where('company_id', tenant::id()));
     *   }
     *
     * The callable receives the query and may only add conditions (where...).
     * It runs on every new query, so it reads the current value (the logged-in company).
     */
    public static function add_global_scope(string $name, callable $scope): void
    {
        static::$globalScopes[static::class][$name] = $scope;
    }

    /**
     * The model's global scopes (registers the ones from booted() on the first call).
     *
     * @return array<string, callable>
     */
    public static function get_global_scopes(): array
    {
        static::boot_if_not_booted();

        return static::$globalScopes[static::class] ?? [];
    }

    /**
     * Whether the model has the global scope.
     */
    public static function has_global_scope(string $name): bool
    {
        return array_key_exists($name, static::get_global_scopes());
    }

    /**
     * Sets (or reads) the polymorphic aliases. Register them at application boot,
     * before the first attachment is saved: changing them later means updating the *_type column.
     *
     *   model::morph_map(['customer' => customer::class, 'invoice' => invoice::class]);
     *
     * Also reads system.database.morph_map from config.
     *
     * @param array<string, string>|null $map Alias => class; null only reads.
     * @return array<string, string>
     */
    public static function morph_map(?array $map = null): array
    {
        if ($map !== null) {
            foreach ($map as $alias => $class) {
                if (!is_string($alias) || !is_subclass_of($class, self::class)) {
                    throw new \InvalidArgumentException("morph_map: [{$alias}] precisa apontar para uma classe de model.");
                }
            }

            self::$morphMap = array_merge(self::$morphMap, $map);
        }

        $fromConfig = function_exists('config') ? (config('system.database.morph_map') ?? []) : [];

        return array_merge(is_array($fromConfig) ? $fromConfig : [], self::$morphMap);
    }

    /**
     * Forgets aliases registered in code (for tests).
     */
    public static function flush_morph_map(): void
    {
        self::$morphMap = [];
    }

    /**
     * Value stored in the *_type column for this model: the morph_map alias
     * or the class name.
     */
    public function get_morph_class(): string
    {
        $alias = array_search(static::class, static::morph_map(), true);

        return $alias === false ? static::class : (string) $alias;
    }

    /**
     * Model class from the *_type column value.
     */
    public static function resolve_morph_class(string $type): string
    {
        $class = static::morph_map()[$type] ?? $type;

        if (!is_subclass_of($class, self::class)) {
            throw new \RuntimeException("Tipo polimórfico desconhecido: [{$type}]. Registre-o em model::morph_map().");
        }

        return $class;
    }

    /**
     * Builds the conventional foreign key from the class name.
     * Ex: PostCategory → post_category_id
     *
     * @return string
     */
    public function get_foreign_key(): string
    {
        $className = basename(str_replace('\\', '/', get_class($this)));

        return strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $className)) . '_id';
    }

    /**
     * Gets an attribute value dynamically.
     *
     * @param string $key Attribute or column name.
     * @return mixed|null
     */
    public function __get(string $key)
    {
        // Already in the in-memory cache: return it without hitting the database
        if (array_key_exists($key, $this->relations)) {
            return $this->relations[$key];
        }

        // If a method with the relation's name exists
        if (method_exists($this, $key)) {
            $relation = $this->$key();

            if ($relation instanceof relation) {
                // Trava contra N+1 (ver lazy_loading_blocked()).
                if ($this->lazy_loading_blocked($key)) {
                    throw new \Exception(
                        "Lazy loading bloqueado para [{$key}] em " . static::class . " (model carregado em lista: N+1). "
                        . "Use with('{$key}') na consulta ou ->load('{$key}') na collection."
                    );
                }

                // If global lazy loading is off, or the relation is in guardedRelations (allowed),
                // it runs the lookup here and caches the result
                return $this->relations[$key] = $relation->get();
            }
        }

        // Not a relation: look it up among the table's ordinary columns
        return $this->attributes[$key] ?? null;
    }

    /**
     * Sets an attribute dynamically.
     * Blocks changing the primary key on existing models.
     *
     * @param string $key Attribute name.
     * @param mixed $value Value to set.
     */
    public function __set(string $key, $value)
    {
        if ($this->exists && $key === $this->primaryKey) {
            return;
        }

        if ($this->is_runtime_attribute($key)) {
            $this->attributes[$key] = $this->cast_attribute($key, $value);

            return;
        }

        // An explicit fillable list is always honored (not tied to debug)
        if (!empty($this->fillable) && !in_array($key, $this->fillable, true)) {
            throw new \Exception("Atributo [$key] não permitido.");
        }

        // A specific guarded list (no '*'): those keys are always blocked in __set
        if (empty($this->fillable) && !empty($this->guarded) && !in_array('*', $this->guarded, true)) {
            if (in_array($key, $this->guarded, true)) {
                throw new \Exception("Atributo [$key] protegido.");
            }
        }

        // guarded=['*'] + empty fillable: allows an intentional single assignment
        // (mass assignment stays blocked in fill/create)

        $this->attributes[$key] = $this->cast_attribute($key, $value);
    }

    /**
     * Finds a row by ID, or throws when it does not exist.
     *
     * @param mixed $value Primary key value.
     * @return static
     * @throws \Exception
     */
    public static function find_or_fail($value)
    {
        return static::query()->find_or_fail($value);
    }

    /**
     * Looks up a row by ID. Returns null when it is not found.
     *
     * @param mixed $value Primary key value.
     * @return static|null
     */
    public static function find($value): ?model
    {
        $class = static::class;

        // With a global scope (the company, for example) the cache does not know who the row
        // was read for: a customer of company 2 would come back for company 1. Hit the database.
        if (static::get_global_scopes() !== []) {
            return static::query()->find($value);
        }

        // Verifica cache
        $cached = static::get_cache($value);

        if ($cached) {
            return $cached;
        }

        $model = static::query()->find($value);

        if ($model) {
            static::set_cache($value, $model);
        }

        return $model;
    }

    /**
     * Whether the model currently exists in the database.
     *
     * @return bool
     */
    public function exists_in_database(): bool
    {
        return $this->exists;
    }

    /**
     * Builds a new model without saving it.
     *
     * @param array $attributes Model data.
     * @return static
     */
    public static function make(array $attributes = [])
    {
        return new static($attributes);
    }

    /**
     * The model's factory, for tests and seeders.
     *
     *   customer::factory()->create();
     *   customer::factory(10)->create();          // same as ->count(10)
     *   customer::factory()->inactive()->make();
     */
    public static function factory(?int $count = null): \MUCRM\engine\database\factories\factory
    {
        $factory = static::$factory !== null
            ? new (static::$factory)()
            : \MUCRM\engine\database\factories\factory::for_model(static::class);

        return $count === null ? $factory : $factory->count($count);
    }

    /**
     * Creates a new instance, fills the attributes, and saves it.
     *
     * @param array $attributes Data for the new row.
     * @return static
     * @throws \Exception
     */
    public static function create(array $attributes)
    {
        $instance = new static($attributes);

        if (!$instance->save()) {
            throw new \Exception("Falha ao criar registro.");
        }

        return $instance;
    }

    /**
     * Fills the model from an array of attributes, honoring mass assignment.
     *
     * @param array $attributes Attributes.
     * @return static
     */
    public function fill(array $attributes)
    {
        $this->fill_attributes($attributes);

        return $this;
    }

    /**
     * Fills the model from an array of attributes, ignoring mass assignment.
     *
     * @param array $attributes Attributes.
     * @return static
     */
    public function force_fill(array $attributes)
    {
        foreach ($attributes as $key => $value) {
            $this->attributes[$key] = $this->cast_attribute($key, $value);
        }

        return $this;
    }

    /**
     * Allows a relation that carries a count or a join
     * @param string $key
     * @return bool
     */
    protected function is_runtime_attribute(string $key): bool
    {
        return str_ends_with($key, '_count')
            || str_contains($key, '.')
            || str_contains($key, '__');
    }

    /**
     * Converts the model and its relations to an array.
     * Stops infinite recursion with a depth limit and a set of visited hashes.
     *
     * @param int $depth Current conversion depth.
     * @param array $visited Hashes already visited.
     * @return array
     */
    public function to_array(int $depth = 0, array &$visited = []): array
    {
        $hash = spl_object_id($this);

        if (isset($visited[$hash]) || $depth >= $this->maxDepth) {
            return [];
        }

        $visited[$hash] = true;

        $data = [];

        // attributes
        foreach ($this->attributes as $key => $value) {
            if (!in_array($key, $this->hidden, true)) {
                $data[$key] = $value;
            }
        }

        // relations
        foreach ($this->relations as $key => $value) {
            if (in_array($key, $this->hidden, true)) {
                continue;
            }

            $data[$key] = $this->serialize_relation_value($value, $depth, $visited);
        }

        // $visited holds only the current path (ancestors): it breaks cycles A → B → A,
        // but the same model shared by several parents is still serialized.
        unset($visited[$hash]);

        return $data;
    }

    /**
     * Starts a new static builder query.
     *
     * @return builder
     */
    public static function query(): builder
    {
        return (new static())->new_query();
    }

    /**
     * Serializes the model for native json_encode.
     *
     * @return mixed
     */
    public function jsonSerialize(): mixed
    {
        return $this->to_array();
    }

    /**
     * Converts the model or its collections to a JSON string.
     *
     * @param int $options Flags for the native json_encode.
     * @return string
     */
    public function to_json(int $options = 0): string
    {
        $json = json_encode(
            $this->jsonSerialize(),
            $options | JSON_THROW_ON_ERROR
        );

        return $json;
    }

    /**
     * Whether the application is running in debug/strict mode.
     *
     * @return bool
     */
    protected static function is_debug(): bool
    {
        return static::$globalStrictMode;
    }

    /**
     * Loads and applies the global settings from the environment.
     */
    public static function boot_config(): void
    {
        $debug = (bool) config("system.debug");

        // Strict fill() in debug (fail early); lazy-load prevention too
        static::$globalStrictMode         = $debug;
        static::$globalPreventLazyLoading = $debug;
    }
}
