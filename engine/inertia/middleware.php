<?php

namespace MUCRM\engine\inertia;

use MUCRM\engine\http\middleware\middleware as base_middleware;

/**
 * Optional: Inertia works without it, because errors, auth, app.name, the version of the build
 * files and the root view already come from the framework. Any code can also add props with
 * inertia()->share().
 *
 * Use it when a group of routes needs its own props or its own root view:
 *
 *   class painel_inertia extends \MUCRM\engine\inertia\middleware
 *   {
 *       protected string $alias = 'painel.inertia';
 *       protected string $root_view = 'painel';
 *
 *       public function share(): array
 *       {
 *           return ['menu' => fn () => menu::for(auth('admin'))];
 *       }
 *   }
 *
 *   uri::group(['middleware' => ['admin', 'painel.inertia']], function () { ... });
 *   // or, on every route: kernel::middleware([painel_inertia::class]);
 */
abstract class middleware extends base_middleware
{
    protected string $alias = 'inertia';

    /** View (.mucrm.php) of the first visit; empty uses config('inertia.root_view'). */
    protected string $root_view = '';

    /**
     * Props this middleware sends to the pages, added to the shared ones. Use closures, so each one
     * runs only when the prop is really sent.
     *
     * @return array<string, mixed>
     */
    public function share(): array
    {
        return [];
    }

    /** Applies the root view and the props, and lets the request continue. */
    public function handle(): bool
    {
        $inertia = manager::instance();

        if ($this->root_view !== '') {
            $inertia->set_root_view($this->root_view);
        }

        $inertia->share($this->share());

        return true;
    }
}
