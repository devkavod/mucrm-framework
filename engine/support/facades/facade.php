<?php

namespace MUCRM\engine\support\facades;

use Exception;
use MUCRM\engine\eloquent\container;

/**
 * Base for facades. A facade lets you call a service without creating the object: each static call
 * goes to the service registered in eloquent\container under the name returned by
 * get_facade_accessor().
 *
 *   class db extends facade
 *   {
 *       protected static function get_facade_accessor(): string
 *       {
 *           return 'db';
 *       }
 *   }
 *
 *   DB::table('customers')->get();   // container::get('db')->table('customers')
 */
abstract class facade
{
    /** Name of the service in the container. Each facade returns its own. */
    protected static function get_facade_accessor(): string
    {
        throw new Exception("A facade não implementou o método get_facade_accessor.");
    }

    /**
     * Finds the service and calls the method on it.
     *
     * @throws Exception When the service is not registered.
     */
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
