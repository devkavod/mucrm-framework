<?php

namespace MUCRM\engine\inertia;

use MUCRM\engine\http\middleware\middleware as base_middleware;

/**
 * Mantido para compatibilidade com apps da 2.1.0; projetos novos não precisam dele.
 * O Inertia funciona sem middleware nenhum: errors, auth, app.name, a versão dos
 * assets e a root view já vêm do framework, e props extras podem ser compartilhadas
 * de qualquer lugar com inertia()->share().
 *
 * Quem já usa continua funcionando. Use em todas as rotas ou só em um grupo:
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
 *   // ou, em todas as rotas: kernel::middleware([painel_inertia::class]);
 */
abstract class middleware extends base_middleware
{
    protected string $alias = 'inertia';

    /** View .mucrm.php da primeira visita; vazio mantém config('inertia.root_view'). */
    protected string $root_view = '';

    /** Versão dos assets; null mantém config('inertia.version') / hash do manifest. */
    public function version(): ?string
    {
        return null;
    }

    /**
     * Props compartilhadas por este middleware (somam com as do framework e com
     * as de inertia()->share() de outros lugares). Use closures para calcular só
     * quando a prop é enviada.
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

        $version = $this->version();

        if ($version !== null) {
            $inertia->set_version($version);
        }

        $inertia->share($this->share());

        return true;
    }
}
