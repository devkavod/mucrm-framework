<?php

namespace MUCRM\engine\support\facades;

use Exception;
use MUCRM\engine\eloquent\container;

/**
 * Base das facades: repassa chamadas estáticas ao serviço registrado no
 * eloquent\container com o nome devolvido por get_facade_accessor().
 *
 *   class db extends facade
 *   {
 *       protected static function get_facade_accessor(): string
 *       {
 *           return 'db';
 *       }
 *   }
 *
 *   DB::table('accounts')->get();   // container::get('db')->table('accounts')
 */
abstract class facade
{
    protected static function get_facade_accessor(): string
    {
        throw new Exception("A facade não implementou o método get_facade_accessor.");
    }

    /**
     * @throws Exception Se o serviço não estiver registrado.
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
