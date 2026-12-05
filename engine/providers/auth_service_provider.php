<?php

namespace MUCRM\engine\providers;

use MUCRM\engine\auth\{personal_access_token, token_manager};
use MUCRM\engine\eloquent\container;
use MUCRM\engine\http\middleware\middleware_registry;

/**
 * Registra os serviços de autenticação da API e descobre os middlewares da aplicação.
 *
 * Registros no container:
 *   auth.tokens      → token_manager
 *   auth.token_model → personal_access_token::class
 *
 * Os middlewares são descobertos automaticamente em app/http/middlewares,
 * sem precisar listá-los aqui.
 */
class auth_service_provider extends service_provider
{
    /**
     * {@inheritdoc}
     */
    public function register(): void
    {
        container::set('auth.token_model', personal_access_token::class);
        container::set('auth.tokens', new token_manager());
    }

    /**
     * {@inheritdoc}
     */
    public function boot(): void
    {
        middleware_registry::discover();
    }
}
