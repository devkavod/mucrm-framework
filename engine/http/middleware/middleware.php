<?php

namespace MUCRM\engine\http\middleware;

/**
 * Classe base dos middlewares MUCRM.
 *
 * Defina o alias na classe (app/shared/middlewares) para uso nas rotas:
 *   protected string $alias = 'user';
 */
abstract class middleware
{
    protected string $alias = '';

    abstract public function handle(): bool;

    public function get_alias(): string
    {
        return $this->alias;
    }
}
