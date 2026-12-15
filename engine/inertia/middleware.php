<?php

namespace MUCRM\engine\inertia;

use MUCRM\engine\http\middleware\middleware as base_middleware;

/**
 * Kept for apps from 2.1.0; new projects do not need it.
 * Inertia works with no middleware: errors, auth, app.name, the asset version,
 * and the root view already come from the framework, and extra props can be
 * shared from anywhere with inertia()->share().
 *
 * Existing apps keep working. Use it on every route or only in a group:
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

    /** .mucrm.php view for the first visit; empty keeps config('inertia.root_view'). */
    protected string $root_view = '';

    /**
     * Props shared by this middleware (added to the framework's and to
     * inertia()->share() from elsewhere). Use closures so they run only when
     * the prop is sent.
     *
     * @return array<string, mixed>
     */
    public function share(): array
    {
        return [];
    }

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
