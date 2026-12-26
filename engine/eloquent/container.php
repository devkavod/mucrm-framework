<?php

namespace MUCRM\engine\eloquent;

/**
 * Keeps objects that the whole application uses (the database connection, for example)
 * under a name, to be found from anywhere.
 *
 *   container::set('mailer', $mailer);                              // object that already exists
 *   container::factory('db', fn () => connection::get_instance());  // created on the first get()
 */
class container
{
    /**
     * Objects and values already created.
     *
     * @var array<string, mixed>
     */
    protected static $entries = [];

    /**
     * Functions that create the objects not used yet.
     *
     * @var array<string, callable>
     */
    protected static $factories = [];

    /**
     * Keeps an object or value under a name (replaces what had the same name).
     *
     * @param string $id Name (e.g. 'db', 'config').
     * @param mixed $value Object or value to keep.
     */
    public static function set(string $id, $value)
    {
        unset(self::$factories[$id]);

        self::$entries[$id] = $value;
    }

    /**
     * Keeps a function that creates the object on the first get(); after that the same object is used.
     * The database connection, for example, only opens when something needs it.
     *
     * @param string $id Name.
     * @param callable $factory Function that creates and returns the object.
     */
    public static function factory(string $id, callable $factory): void
    {
        unset(self::$entries[$id]);

        self::$factories[$id] = $factory;
    }

    /**
     * Returns the object or value kept under this name.
     *
     * @param string $id Name.
     * @param mixed $default Returned when the name does not exist.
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
     * Is there something under this name? (It does not create the object.)
     *
     * @param string $id Name.
     * @return bool
     */
    public static function has(string $id): bool
    {
        return isset(self::$entries[$id]) || isset(self::$factories[$id]);
    }
}
