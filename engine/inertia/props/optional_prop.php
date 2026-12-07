<?php

namespace MUCRM\engine\inertia\props;

/**
 * Fora da primeira visita; só é calculada quando um partial reload a pede:
 *
 *   'users' => inertia()->optional(fn () => user::all())
 *   router.reload({ only: ['users'] })
 */
final class optional_prop extends prop implements ignore_first_load
{
    public function __construct(\Closure $callback)
    {
        parent::__construct($callback);
    }
}
