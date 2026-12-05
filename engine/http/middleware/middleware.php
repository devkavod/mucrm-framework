<?php

namespace MUCRM\engine\http\middleware;

/**
 * Classe base dos middlewares.
 *
 *   // app/http/middlewares/ensure_active.php
 *   class ensure_active extends middleware
 *   {
 *       protected string $alias = 'active';
 *
 *       public function handle(): bool
 *       {
 *           return auth::check('user');
 *       }
 *   }
 *
 *   uri::group(['middleware' => ['active']], function () { ... });
 *
 * Crie com: php mucrm make:middleware ensure_active --alias=active
 */
abstract class middleware
{
    protected string $alias = '';

    /**
     * Executa a verificação. Devolva false para interromper a requisição (antes,
     * responda ou redirecione, ex.: res()->to('/')).
     */
    abstract public function handle(): bool;

    /**
     * Alias usado nas rotas ('' quando a classe não define um).
     */
    public function get_alias(): string
    {
        return $this->alias;
    }
}
