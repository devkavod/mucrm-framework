<?php

namespace MUCRM\engine\core;

final class container
{
    /** @var array<string, mixed> */
    private static array $instances = [];

    /** @var array<string, callable> */
    private static array $factories = [];

    public static function set(string $id, mixed $value): void
    {
        self::$instances[$id] = $value;
    }

    public static function factory(string $id, callable $factory): void
    {
        self::$factories[$id] = $factory;
    }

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

    public static function has(string $id): bool
    {
        return array_key_exists($id, self::$instances) || isset(self::$factories[$id]);
    }
}
