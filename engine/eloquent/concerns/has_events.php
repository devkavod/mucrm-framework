<?php

namespace MUCRM\engine\eloquent\concerns;

/**
 * Trait has_events
 *
 * Model events: functions that run when a record is created, updated, saved or deleted.
 * The ones ending in "ing" run before (returning false cancels), the ones ending in "ed" run after.
 *
 * @property-read array $attributes
 * @property-read array $original
 * @property-read array $relations
 * @property-read bool $suppressEvents
 * @property-read array $bootedModels
 * @property array $events
 * @property-read int $cacheTTL
 * @property array $modelCache
 */
trait has_events
{
    /**
     * Runs the functions registered for an event.
     *
     * @param string $event Event name.
     * @return bool false when one of them cancelled the operation.
     */
    protected function fire_event(string $event): bool
    {
        if ($this->suppressEvents) {
            return true;
        }

        $class = static::class;

        if (!empty(static::$events[$class][$event])) {
            foreach (static::$events[$class][$event] as $callback) {
                $result = $callback($this);

                if ($result === false) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Registers a function for an event of this model.
     *
     * @param string $event Event name.
     * @param callable $callback Callback to run.
     */
    protected static function register_event(string $event, callable $callback)
    {
        $class = static::class;

        static::$events[$class][$event][] = $callback;
    }

    /**
     * Runs before a new record is inserted. Returning false cancels the insert.
     *
     * @param callable $callback Callback.
     */
    public static function creating($callback)
    {
        static::register_event('creating', $callback);
    }

    /**
     * Runs after a new record is inserted.
     *
     * @param callable $callback Callback.
     */
    public static function created($callback)
    {
        static::register_event('created', $callback);
    }

    /**
     * Runs before an existing record is updated. Returning false cancels the update.
     *
     * @param callable $callback Callback.
     */
    public static function updating($callback)
    {
        static::register_event('updating', $callback);
    }

    /**
     * Runs after an existing record is updated.
     *
     * @param callable $callback Callback.
     */
    public static function updated($callback)
    {
        static::register_event('updated', $callback);
    }

    /**
     * Runs before any save(), new or existing record. Returning false cancels it.
     *
     * @param callable $callback Callback.
     */
    public static function saving($callback)
    {
        static::register_event('saving', $callback);
    }

    /**
     * Runs after any save(), new or existing record.
     *
     * @param callable $callback Callback.
     */
    public static function saved($callback)
    {
        static::register_event('saved', $callback);
    }

    /**
     * Runs before the record is deleted. Returning false cancels it.
     *
     * @param callable $callback Callback.
     */
    public static function deleting($callback)
    {
        static::register_event('deleting', $callback);
    }

    /**
     * Runs after the record is deleted.
     *
     * @param callable $callback Callback.
     */
    public static function deleted($callback)
    {
        static::register_event('deleted', $callback);
    }

    /**
     * Prepares the model class the first time it is used.
     *
     * Runs the boot{TraitName}() method of each trait of the model and then booted(), only once
     * per class.
     */
    protected static function boot_if_not_booted()
    {
        $class = static::class;

        if (!isset(static::$bootedModels[$class])) {
            static::$bootedModels[$class] = true;

            // Run boot{TraitName}() of each trait
            static::boot_traits();

            // The model's own booted(), if it has one
            if (method_exists($class, 'booted')) {
                $class::booted();
            }
        }
    }

    /**
     * Runs the boot{TraitName}() method of each trait of the model.
     *
     * Also looks at the traits used by other traits, and calls
     * any static method with a name in this format.
     */
    protected static function boot_traits(): void
    {
        $class = static::class;

        foreach (static::class_uses_recursive($class) as $trait) {
            $traitBaseName = basename(str_replace('\\', '/', $trait));
            $method        = 'boot' . $traitBaseName;

            if (method_exists($class, $method)) {
                forward_static_call([$class, $method]);
            }
        }
    }

    /**
     * Returns all the traits of a class, including the traits used by its traits.
     *
     * @param string $class Fully qualified class name.
     * @return array Full names of the traits.
     */
    protected static function class_uses_recursive(string $class): array
    {
        $results = [];

        foreach (array_reverse(class_parents($class) ?: []) as $parent) {
            $results = array_merge($results, static::trait_uses_recursive($parent));
        }

        $results = array_merge($results, static::trait_uses_recursive($class));

        return array_unique($results);
    }

    /**
     * Returns the traits used by a trait, and the ones that those use.
     *
     * @param string $trait Fully qualified class or trait name.
     * @return array Full names of the traits.
     */
    protected static function trait_uses_recursive(string $trait): array
    {
        $traits = class_uses($trait) ?: [];

        foreach ($traits as $t) {
            $traits = array_merge($traits, static::trait_uses_recursive($t));
        }

        return $traits;
    }
}
