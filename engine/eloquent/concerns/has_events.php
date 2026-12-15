<?php

namespace MUCRM\engine\eloquent\concerns;

/**
 * Trait has_events
 *
 * Model lifecycle events (creating, created, saving, saved, updating, updated,
 * deleting, deleted).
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
     * Fires a model event.
     *
     * @param string $event Event name.
     * @return bool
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
     * Registers a callback for a model event.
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
     * Registers a 'creating' event.
     *
     * @param callable $callback Callback.
     */
    public static function creating($callback)
    {
        static::register_event('creating', $callback);
    }

    /**
     * Registers a 'created' event.
     *
     * @param callable $callback Callback.
     */
    public static function created($callback)
    {
        static::register_event('created', $callback);
    }

    /**
     * Registers an 'updating' event.
     *
     * @param callable $callback Callback.
     */
    public static function updating($callback)
    {
        static::register_event('updating', $callback);
    }

    /**
     * Registers an 'updated' event.
     *
     * @param callable $callback Callback.
     */
    public static function updated($callback)
    {
        static::register_event('updated', $callback);
    }

    /**
     * Registers a 'saving' event.
     *
     * @param callable $callback Callback.
     */
    public static function saving($callback)
    {
        static::register_event('saving', $callback);
    }

    /**
     * Registers a 'saved' event.
     *
     * @param callable $callback Callback.
     */
    public static function saved($callback)
    {
        static::register_event('saved', $callback);
    }

    /**
     * Registers a 'deleting' event.
     *
     * @param callable $callback Callback.
     */
    public static function deleting($callback)
    {
        static::register_event('deleting', $callback);
    }

    /**
     * Registers a 'deleted' event.
     *
     * @param callable $callback Callback.
     */
    public static function deleted($callback)
    {
        static::register_event('deleted', $callback);
    }

    /**
     * Boots the class if it has not been booted yet.
     *
     * Finds boot{TraitName}() methods on every trait the model uses and runs
     * them once per class.
     */
    protected static function boot_if_not_booted()
    {
        $class = static::class;

        if (!isset(static::$bootedModels[$class])) {
            static::$bootedModels[$class] = true;

            // Boot every trait (boot{TraitName})
            static::boot_traits();

            // Custom model callback, when defined
            if (method_exists($class, 'booted')) {
                $class::booted();
            }
        }
    }

    /**
     * Runs the boot{TraitName}() methods of every trait the model uses.
     *
     * Walks the class traits recursively (including traits of traits) and calls
     * any static method that follows the boot{TraitName} convention.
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
     * Returns every trait used by a class, including traits of traits.
     *
     * @param string $class Fully qualified class name.
     * @return array List of trait FQCNs.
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
     * Returns every trait used by a class or trait, recursively.
     *
     * @param string $trait Fully qualified class or trait name.
     * @return array List of trait FQCNs.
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
