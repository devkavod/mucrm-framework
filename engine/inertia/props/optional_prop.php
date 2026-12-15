<?php

namespace MUCRM\engine\inertia\props;

/**
 * Left off the first visit; resolved only when a partial reload asks for it:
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
