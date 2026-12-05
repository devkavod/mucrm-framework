<?php

namespace MUCRM\engine\support\facades;

use Exception;
use MUCRM\engine\eloquent\container;

abstract class facade
{
    protected static function get_facade_accessor(): string
    {
        throw new Exception("A facade não implementou o método get_facade_accessor.");
    }

    public static function __callStatic($method, $arguments)
    {
        $accessor = static::get_facade_accessor();

        $instance = container::get($accessor);

        if (!$instance) {
            throw new Exception("A instância '{$accessor}' não foi encontrada no container.");
        }

        return $instance->$method(...$arguments);
    }
}
