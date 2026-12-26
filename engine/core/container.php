<?php

namespace MUCRM\engine\core;

/**
 * Keeps shared objects (services) by name, so any part of the app can get them with app().
 *
 *   container::set('mailer', $mailer);                    // ready instance
 *   container::factory('report', fn () => new report());  // built on the first get()
 *
 *   app('report');
 *
 * It is separate from eloquent\container, where boot registers db, router, and auth.*.
 */
final class container
{
    /** @var array<string, mixed> */
    private static array $instances = [];

    /** @var array<string, callable> */
    private static array $factories = [];

    /**
     * Registers an object or value (replaces the one that had the same name).
     */
    public static function set(string $id, mixed $value): void
    {
        self::$instances[$id] = $value;
    }

    /**
     * Registers a function that builds the service. It runs on the first get(), and the same object
     * is returned after that.
     */
    public static function factory(string $id, callable $factory): void
    {
        self::$factories[$id] = $factory;
    }

    /**
     * The service with this name.
     *
     * @throws \RuntimeException If the service is not registered.
     */
    public static function get(string $id): mixed
    {
        if (array_key_exists($id, self::$instances)) {
            return self::$instances[$id];
        }

        if (isset(self::$factories[$id])) {
            self::$instances[$id] = (self::$factories[$id])();

            return self::$instances[$id];
        }

        throw new \RuntimeException("Serviço não registrado: {$id}");
    }

    /**
     * Is there a service with this name?
     */
    public static function has(string $id): bool
    {
        return array_key_exists($id, self::$instances) || isset(self::$factories[$id]);
    }
}
