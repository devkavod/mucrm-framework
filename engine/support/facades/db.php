<?php

namespace MUCRM\engine\support\facades;

/**
 * Short way to use the database: DB::table('customers')->get().
 *
 * @mixin \PDO
 */
class db extends facade
{
    /** Name of the database connection in the container. */
    protected static function get_facade_accessor(): string
    {
        return 'db';
    }
}
