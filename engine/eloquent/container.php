<?php

namespace MUCRM\engine\eloquent;

/**
 * Registers and retrieves global dependencies (service container).
 * Used to store database instances, configuration, and services.
 *
 *   container::set('mailer', $mailer);                              // ready-made instance
 *   container::factory('db', fn () => connection::get_instance());  // created on the first get()
 */
class container
{
    /**
     * Stores registered instances and values.
     *
     * @var array<string, mixed>
     */
    protected static $entries = [];

    /**
     * Factories not yet resolved.
     *
     * @var array<string, callable>
     */
    protected static $factories = [];

    /**
     * Registers a service or value in the container (replaces a factory with the same id).
     *
     * @param string $id Unique identifier (e.g. 'db', 'config').
     * @param mixed $value The instance or value to store.
     */
    public static function set(string $id, $value)
    {
        unset(self::$factories[$id]);

        self::$entries[$id] = $value;
    }

    /**
     * Registers a factory: the service is created on the first get() and reused after that.
     * The database connection, for example, opens only when something actually uses it.
     *
     * @param string $id Unique identifier.
     * @param callable $factory Creates the service.
     */
    public static function factory(string $id, callable $factory): void
    {
        unset(self::$entries[$id]);

        self::$factories[$id] = $factory;
    }

    /**
     * Retrieves a service or value from the container.
     *
     * @param string $id Unique identifier.
     * @param mixed $default Value returned when the id does not exist.
     * @return mixed
     */
    public static function get(string $id, $default = null)
    {
        if (isset(self::$factories[$id]) && !array_key_exists($id, self::$entries)) {
            $factory = self::$factories[$id];

            self::$entries[$id] = $factory();
            unset(self::$factories[$id]);
        }

        return self::$entries[$id] ?? $default;
    }

    /**
     * Checks whether a service or value exists in the container (without creating pending factories).
     *
     * @param string $id Unique identifier.
     * @return bool
     */
    public static function has(string $id): bool
    {
        return isset(self::$entries[$id]) || isset(self::$factories[$id]);
    }
}
