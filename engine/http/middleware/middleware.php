<?php

namespace MUCRM\engine\http\middleware;

/**
 * Base class for middleware.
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
 * Create one with: php mucrm make:middleware ensure_active --alias=active
 */
abstract class middleware
{
    protected string $alias = '';

    /**
     * Runs the check. Return false to stop the request (answer or redirect
     * first, e.g. res()->to('/')).
     */
    abstract public function handle(): bool;

    /**
     * Alias used on routes ('' when the class does not define one).
     */
    public function get_alias(): string
    {
        return $this->alias;
    }
}
