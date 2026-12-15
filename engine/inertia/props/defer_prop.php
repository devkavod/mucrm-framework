<?php

namespace MUCRM\engine\inertia\props;

/**
 * Left off the first visit; the client asks for the value right after the page
 * appears. Props in the same group arrive together in one request.
 *
 *   'stats' => inertia()->defer(fn () => report::stats(), 'dashboard')
 */
final class defer_prop extends prop implements ignore_first_load
{
    use mergeable;

    public function __construct(\Closure $callback, private string $group = 'default')
    {
        parent::__construct($callback);
    }

    public function group(): string
    {
        return $this->group !== '' ? $this->group : 'default';
    }
}
