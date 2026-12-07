<?php

namespace MUCRM\engine\inertia\props;

/**
 * Fora da primeira visita; o cliente pede o valor logo depois que a página
 * aparece. Props do mesmo grupo vêm juntas na mesma requisição.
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
