<?php

namespace MUCRM\http\middlewares;

use MUCRM\engine\inertia\middleware;

/**
 * Inertia: o que toda página recebe, versão dos assets e root view.
 * Roda em todas as rotas (registrado em bootstrap/app.php).
 */
class handle_inertia_requests extends middleware
{
    /** View da primeira visita: themes/{tema}/app.mucrm.php. */
    protected string $root_view = 'app';

    /**
     * Props de toda página (page.props no JavaScript). Closures só rodam
     * quando a prop vai na resposta.
     *
     * @return array<string, mixed>
     */
    public function share(): array
    {
        return array_merge(parent::share(), [
            'app' => fn () => [
                'name' => (string) config('app.server.name', 'MUCRM'),
            ],
            'auth' => fn () => [
                'user' => ($user = auth()) ? ['id' => $user->id, 'name' => $user->name] : null,
            ],
        ]);
    }
}
