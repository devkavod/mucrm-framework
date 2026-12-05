<?php

namespace MUCRM\engine\providers;

use MUCRM\engine\auth\{personal_access_token, token_manager};
use MUCRM\engine\eloquent\container;
use MUCRM\engine\http\middleware\middleware_registry;

/**
 * Provider de autenticação API (Sanctum leve).
 *
 * Bindings:
 *   auth.tokens      → token_manager
 *   auth.token_model → personal_access_token::class
 *
 * Middlewares HTTP são auto-descobertos em app/Http/Middlewares
 * (não é necessário listá-los aqui — pasta Engine pode ser criptografada).
 *
 * @package App\mucrm\engine\providers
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
