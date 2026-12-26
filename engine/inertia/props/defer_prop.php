<?php

namespace MUCRM\engine\inertia\props;

/**
 * A prop left out of the first visit. The browser asks for it right after the page appears.
 * Props of the same group come in one request.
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

    /** Name of the group ('default' when none was given). */
    public function group(): string
    {
        return $this->group !== '' ? $this->group : 'default';
    }
}
