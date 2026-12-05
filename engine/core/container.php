<?php

namespace MUCRM\engine\core;

/**
 * Container de serviços simples, acessado pelo helper app().
 *
 *   container::set('mailer', $mailer);                    // instância pronta
 *   container::factory('report', fn () => new report());  // criada no primeiro get()
 *
 *   app('report');
 *
 * É independente de eloquent\container, onde o boot registra db, router e auth.*.
 */
final class container
{
    /** @var array<string, mixed> */
    private static array $instances = [];

    /** @var array<string, callable> */
    private static array $factories = [];

    /**
     * Registra uma instância ou valor (substitui o registro anterior).
     */
    public static function set(string $id, mixed $value): void
    {
        self::$instances[$id] = $value;
    }

    /**
     * Registra uma fábrica: o serviço é criado no primeiro get() e reaproveitado depois.
     */
    public static function factory(string $id, callable $factory): void
    {
        self::$factories[$id] = $factory;
    }

    /**
     * @throws \RuntimeException Se o serviço não estiver registrado.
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
     * Indica se há instância ou fábrica registrada para o id.
     */
    public static function has(string $id): bool
    {
        return array_key_exists($id, self::$instances) || isset(self::$factories[$id]);
    }
}
