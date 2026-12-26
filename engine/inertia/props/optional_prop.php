<?php

namespace MUCRM\engine\inertia\props;

/**
 * A prop sent only when the page asks for it:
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
