<?php

namespace MUCRM\engine\eloquent;

use JsonSerializable;
use MUCRM\engine\eloquent\concerns\{has_attributes, has_events, has_relationships, interacts_with_database};
use MUCRM\engine\eloquent\relations\relation;

/**
 * Base class of the models. Each object is one row of a table, and it saves itself.
 *
 * Joins the traits that take care of attributes and casts, relations, saving, and events.
 * Application models extend MUCRM\engine\database\schema, which extends this class.
 */
abstract class model implements JsonSerializable
{
    use has_attributes;
    use has_relationships;
    use interacts_with_database;
    use has_events;

    /**
     * true to throw an error when fill() receives a field that is not allowed (all models).
     */
    protected static bool $globalStrictMode = false;

    /**
     * true to block, in all models, loading a relation only when it is accessed.
     */
    protected static bool $globalPreventLazyLoading = false;

    /**
     * Global scopes (conditions added to every query) by class: [class][name] => callable(builder).
     *
     * @var array<string, array<string, callable>>
     */
    protected static array $globalScopes = [];

    /**
     * Short names used in polymorphic relations: 'customer' => customer::class. The short name
     * is stored in the *_type column; without one, the class name is stored.
     *
     * @var array<string, string>
     */
    protected static array $morphMap = [];

    /**
     * true while the events must not run (save_quietly()).
     */
    protected bool $suppressEvents = false;

    /**
     * true to block, in this model, loading a relation only when it is accessed.
     */
    protected bool $preventLazyLoading = false;

    /**
     * true when this model came in a list, with other models. In debug mode only those models are
     * not allowed to load a relation on access, because in a loop each one would run
     * its own query (the N+1 problem).
     */
    protected bool $batchHydrated = false;

    /**
     * true to check the attributes in this model even outside debug mode.
     */
    protected bool $strictAttributes = false;

    /**
     * true to fill in created_at and updated_at automatically.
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
     * Current level while converting the model to JSON.
     */
    protected int $serializationDepth = 0;

    /**
     * How many levels of relations to_array() and JSON include. A repeated
     * model (A → B → A) is already stopped by another check;
     * this limit is only extra protection.
     */
    protected int $maxDepth = 10;

    /**
     * Functions registered for the events of each model.
     */
    protected static array $events = [];

    /**
     * Model classes that were already prepared (see boot_if_not_booted()).
     */
    protected static array $bootedModels = [];

    /**
     * Attributes that fill() does not accept. '*' means all of them.
     */
    protected array $guarded = ['*'];

    /**
     * Strict mode of this model for the fillable fields.
     */
    protected bool $strict = false;

    /**
     * Current attributes of the model.
     */
    protected array $attributes = [];

    /**
     * Relations already loaded.
     */
    protected array $relations = [];

    /**
     * Values when the record was loaded or saved, to know what changed.
     */
    protected array $original = [];

    /**
     * Names in $attributes that are not columns of the table (see set_computed()).
     *
     * @var array<string, true>
     */
    protected array $computed = [];

    /**
     * Table name in the database.
     */
    protected string $table;

    /**
     * Primary key column name.
     */
    protected string $primaryKey = 'id';

    /**
     * Database connection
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
     * A relation between models of different connections is loaded with separate
     * queries (with/load); where_has and join do not work between two databases.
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
     * Does the record already exist in the database?
     */
    public bool $exists = false;

    /**
     * Fields that may be filled in from an array (fill(), create(), update()).
     * @var array
     */
    protected $fillable = [];

    /**
     * Type of each attribute, to convert it by itself (e.g. ['active' => 'boolean']).
     * @var array
     */
    protected $casts = [];

    /**
     * Fields left out of to_array() and JSON (password, for example).
     * @var array
     */
    protected $hidden = [];

    /**
     * Creates the model.
     *
     * @param array $attributes Initial values.
     * @param bool $exists true when the values came from the database.
     */
    public function __construct(array $attributes = [], bool $exists = false)
    {
        $this->db     = $this->resolve_connection();
        $this->exists = $exists;

        if ($exists) {
            // From the database: accept all the values and only convert the types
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
     * Turns strict mode on or off for all models (not allowed attributes and relations loaded on access give an error).
     *
     * @param bool $enabled
     */
    public static function strict_mode(bool $enabled = true): void
    {
        static::$globalStrictMode         = $enabled;
        static::$globalPreventLazyLoading = $enabled;
    }

    /**
     * Returns a new query of this model's table, without the global scopes.
     *
     * @return builder
     */
    protected function new_base_query(): builder
    {
        return (new builder($this->db, $this->get_table(), static::class))
            ->set_primary_key($this->primaryKey);
    }

    /**
     * This model's connection. The default one comes from the container, so a test can change it; a
     * named one comes from connection::get_instance($name).
     */
    protected function resolve_connection(): mixed
    {
        if ($this->connection === null || \MUCRM\engine\database\connection::canonical_name($this->connection) === 'default') {
            return container::get('db');
        }

        return \MUCRM\engine\database\connection::get_instance($this->connection);
    }

    /** Name of the model's connection (null = the default). */
    public function get_connection_name(): ?string
    {
        return $this->connection;
    }

    /**
     * Returns the table name.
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
     * The same as get_primary_key().
     * Used by traits such as has_uuids.
     *
     * @return string
     */
    public function get_key_name(): string
    {
        return $this->primaryKey;
    }

    /**
     * Does the database generate the primary key (1, 2, 3...)?
     * A trait such as has_uuids may change the answer.
     *
     * @return bool
     */
    public function get_incrementing(): bool
    {
        return true;
    }

    /**
     * Type of the primary key ('int' or 'string').
     * A trait such as has_uuids may change it.
     *
     * @return string
     */
    public function get_key_type(): string
    {
        return 'int';
    }

    /**
     * PHP calls this for a static method that does not exist here: customer::where(...) starts a query.
     *
     * @param string $method Method of the query builder (where, order_by, and so on).
     * @param array $parameters Arguments of the call.
     * @return mixed The builder, or the query result.
     */
    public static function __callStatic(string $method, array $parameters)
    {
        return (new static())->new_query()->$method(...$parameters);
    }

    /**
     * Lets isset() and empty() work with attributes and relations.
     *
     * @param string $key Attribute name.
     * @return bool
     */
    public function __isset(string $key): bool
    {
        if (isset($this->attributes[$key])) {
            return true;
        }

        // The relation is loaded: answer with its real value (null = there is none).
        if (array_key_exists($key, $this->relations)) {
            return $this->relations[$key] !== null;
        }

        // The relation is not loaded yet: load it, as in a normal access.
        // If that is blocked, isset() and ?? only return false, without an error.
        if ($this->is_relation_method($key)) {
            if ($this->lazy_loading_blocked($key)) {
                return false;
            }

            return $this->__get($key) !== null;
        }

        return false;
    }

    /**
     * Is loading this relation on access blocked? In a loop, each model would run its own
     * query (the N+1 problem). It is blocked:
     *  - always, when the model has $preventLazyLoading;
     *  - in debug mode, only for models that came in a list. A single model
     *    (find, first, auth(), load) loads freely.
     * The relations in $allowLazy are never blocked.
     */
    protected function lazy_loading_blocked(string $key): bool
    {
        $blocked = $this->preventLazyLoading
            || (static::$globalPreventLazyLoading && $this->batchHydrated);

        return $blocked && !in_array($key, $this->allowLazy ?? [], true);
    }

    /**
     * Is $key a relation? It must be a public method without required parameters, written
     * in the app's model (not in the framework) and returning a relation.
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

        // Methods of the framework's traits (load, to_array, save...) are not relations.
        $file = str_replace('\\', '/', (string) $method->getFileName());

        // Folder of this file (engine/eloquent), wherever the framework is installed.
        if (str_starts_with($file, str_replace('\\', '/', __DIR__) . '/')) {
            return false;
        }

        return $this->$key() instanceof relation;
    }

    /**
     * Changes the attributes and saves, without running the events.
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
     * Can this attribute be filled in with fill()? (See $fillable.)
     *
     * @param string $key Attribute name.
     * @return bool
     */
    public function is_fillable(string $key): bool
    {
        return in_array($key, $this->fillable);
    }

    /**
     * Is this attribute protected from fill()? (See $guarded.)
     *
     * @param string $key Attribute name.
     * @return bool
     */
    public function is_guarded(string $key): bool
    {
        return in_array('*', $this->guarded) || in_array($key, $this->guarded);
    }

    /**
     * Returns the value of an attribute.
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
     * Default name of a pivot table (the middle table of a many-to-many): the two model names in
     * alphabetical order. E.g. Project + Employee = employee_project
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
     * Names of the date columns that the model fills in by itself ([created, updated]), or null
     * when $timestamps is false. Used by upsert().
     *
     * @return array{0: string, 1: string}|null
     */
    public function timestamp_columns(): ?array
    {
        return $this->timestamps ? [$this->createdAt, $this->updatedAt] : null;
    }

    /**
     * Returns a new query of this model, with its global scopes.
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
     * The function receives the query and may only add conditions (where...).
     * It runs in every new query, so it always reads the current value (the company of the logged in user).
     */
    public static function add_global_scope(string $name, callable $scope): void
    {
        static::$globalScopes[static::class][$name] = $scope;
    }

    /**
     * The model's global scopes (the first call runs booted(), which registers them).
     *
     * @return array<string, callable>
     */
    public static function get_global_scopes(): array
    {
        static::boot_if_not_booted();

        return static::$globalScopes[static::class] ?? [];
    }

    /**
     * Does the model have this global scope?
     */
    public static function has_global_scope(string $name): bool
    {
        return array_key_exists($name, static::get_global_scopes());
    }

    /**
     * Sets (or only returns) the short names of the polymorphic relations. Set them when the application
     * starts, before saving the first attachment: to change one later, update the *_type column too.
     *
     *   model::morph_map(['customer' => customer::class, 'invoice' => invoice::class]);
     *
     * Also reads system.database.morph_map from config.
     *
     * @param array<string, string>|null $map Short name => class; null only returns the current ones.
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
     * Forgets the short names set in code (for tests).
     */
    public static function flush_morph_map(): void
    {
        self::$morphMap = [];
    }

    /**
     * What is stored in the *_type column for this model: its short name in morph_map()
     * or the class name.
     */
    public function get_morph_class(): string
    {
        $alias = array_search(static::class, static::morph_map(), true);

        return $alias === false ? static::class : (string) $alias;
    }

    /**
     * Finds the model class from the value of the *_type column.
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
     * Default name of the foreign key that points to this model.
     * E.g. PostCategory → post_category_id
     *
     * @return string
     */
    public function get_foreign_key(): string
    {
        $className = basename(str_replace('\\', '/', get_class($this)));

        return strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $className)) . '_id';
    }

    /**
     * PHP calls this when reading $model->name: returns a relation or an attribute.
     *
     * @param string $key Name of the attribute or relation.
     * @return mixed|null
     */
    public function __get(string $key)
    {
        // The relation is already loaded: return it without a query
        if (array_key_exists($key, $this->relations)) {
            return $this->relations[$key];
        }

        // There is a method with this name: it may be a relation
        if (method_exists($this, $key)) {
            $relation = $this->$key();

            if ($relation instanceof relation) {
                // Do not run one query per model in a list (see lazy_loading_blocked()).
                if ($this->lazy_loading_blocked($key)) {
                    throw new \Exception(
                        "Lazy loading bloqueado para [{$key}] em " . static::class . " (model carregado em lista: N+1). "
                        . "Use with('{$key}') na consulta ou ->load('{$key}') na collection."
                    );
                }

                // Not blocked: load the relation now and keep it for the
                // next access
                return $this->relations[$key] = $relation->get();
            }
        }

        // Not a relation: return the attribute with this name
        return $this->attributes[$key] ?? null;
    }

    /**
     * PHP calls this when writing $model->name = value.
     * The primary key of a record that already exists cannot be changed.
     *
     * @param string $key Name of the attribute.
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

        // With a $fillable list, only the fields in it are accepted, in debug mode or not
        if (!empty($this->fillable) && !in_array($key, $this->fillable, true)) {
            throw new \Exception("Atributo [$key] não permitido.");
        }

        // With a $guarded list (without '*'), the fields in it are always refused
        if (empty($this->fillable) && !empty($this->guarded) && !in_array('*', $this->guarded, true)) {
            if (in_array($key, $this->guarded, true)) {
                throw new \Exception("Atributo [$key] protegido.");
            }
        }

        // Without $fillable, and with guarded = ['*'], a single field can be set here on
        // purpose; fill() and create() still refuse it

        $this->attributes[$key] = $this->cast_attribute($key, $value);
    }

    /**
     * Finds a record by ID, and throws an error when it does not exist.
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
     * Finds a record by ID. Returns null when it does not exist.
     *
     * @param mixed $value Primary key value.
     * @return static|null
     */
    public static function find($value): ?model
    {
        return static::query()->find($value);
    }

    /**
     * Does the record already exist in the database?
     *
     * @return bool
     */
    public function exists_in_database(): bool
    {
        return $this->exists;
    }

    /**
     * Creates a model without saving it.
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
     * Creates a record: fills in the attributes and saves it.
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
     * Fills in the model from an array. Only the fields allowed in $fillable are accepted.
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
     * Fills in the model from an array, with any field. Never use it with data from a form.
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
     * Is this a value that a query adds to the model without being a column (a count or a join)?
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
     * Turns the model and its loaded relations into an array.
     * It has a depth limit and skips a model that is already being converted, so it never runs forever.
     *
     * @param int $depth Current level (0 is the first model).
     * @param array $visited Models being converted at this moment.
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

        // Attributes
        foreach ($this->attributes as $key => $value) {
            if (!in_array($key, $this->hidden, true)) {
                $data[$key] = $value;
            }
        }

        // Relations
        foreach ($this->relations as $key => $value) {
            if (in_array($key, $this->hidden, true)) {
                continue;
            }

            $data[$key] = $this->serialize_relation_value($value, $depth, $visited);
        }

        // $visited has only the models above this one. That stops A → B → A from repeating
        // forever, but the same model under several parents is still included.
        unset($visited[$hash]);

        return $data;
    }

    /**
     * Starts a new query of this model.
     *
     * @return builder
     */
    public static function query(): builder
    {
        return (new static())->new_query();
    }

    /**
     * Called by json_encode() to know what to write for this model.
     *
     * @return mixed
     */
    public function jsonSerialize(): mixed
    {
        return $this->to_array();
    }

    /**
     * Turns the model into JSON text.
     *
     * @param int $options Flags of json_encode().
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
     * Is the application in debug mode?
     *
     * @return bool
     */
    protected static function is_debug(): bool
    {
        return static::$globalStrictMode;
    }

    /**
     * Reads the general settings of the models from the config.
     */
    public static function boot_config(): void
    {
        $debug = (bool) config("system.debug");

        // In debug mode, give an error for a field that fill() does not accept and for a relation loaded on access in a list
        static::$globalStrictMode         = $debug;
        static::$globalPreventLazyLoading = $debug;
    }
}
