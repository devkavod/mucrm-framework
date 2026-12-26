<?php

namespace MUCRM\engine\support\facades;

/**
 * Short way to declare routes: uri::get('/orders', ...).
 *
 * @method static void group(array $attributes, \Closure $callback)
 * @method static \MUCRM\engine\router\router get(string $route, $handler, ?string $name = null)
 * @method static \MUCRM\engine\router\router post(string $route, $handler, ?string $name = null)
 * @method static \MUCRM\engine\router\router put(string $route, $handler, ?string $name = null)
 * @method static \MUCRM\engine\router\router patch(string $route, $handler, ?string $name = null)
 * @method static \MUCRM\engine\router\router delete(string $route, $handler, ?string $name = null)
 * @method static bool dispatch()
 *
 * @see \MUCRM\engine\router\router
 */
class uri extends facade
{
    /** Name of the router in the container. */
    protected static function get_facade_accessor(): string
    {
        return 'router';
    }
}
