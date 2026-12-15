<?php

namespace MUCRM\engine\core;

/**
 * Simple service container, reached through the app() helper.
 *
 *   container::set('mailer', $mailer);                    // ready instance
 *   container::factory('report', fn () => new report());  // built on the first get()
 *
 *   app('report');
 *
 * Independent of eloquent\container, where boot registers db, router, and auth.*.
 */
final class container
{
    /** @var array<string, mixed> */
    private static array $instances = [];

    /** @var array<string, callable> */
    private static array $factories = [];

    /**
     * Registers an instance or value (replaces any previous binding).
     */
    public static function set(string $id, mixed $value): void
    {
        self::$instances[$id] = $value;
    }

    /**
     * Registers a factory: the service is created on the first get() and reused after that.
     */
    public static function factory(string $id, callable $factory): void
    {
        self::$factories[$id] = $factory;
    }

    /**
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
     * Whether an instance or factory is registered for this id.
     */
    public static function has(string $id): bool
    {
        return array_key_exists($id, self::$instances) || isset(self::$factories[$id]);
    }
}
