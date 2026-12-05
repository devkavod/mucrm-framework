<?php

namespace MUCRM\engine\support\facades;

/**
 * @mixin \PDO
 */
class db extends facade
{
    protected static function get_facade_accessor(): string
    {
        return 'db';
    }
}
