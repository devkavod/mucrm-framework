<?php

namespace MUCRM\engine\providers;

use MUCRM\engine\auth\{personal_access_token, token_manager};
use MUCRM\engine\eloquent\container;
use MUCRM\engine\http\middleware\middleware_registry;

/**
 * Registers the API login services and finds the app's middleware.
 *
 * In the container:
 *   auth.tokens      → token_manager
 *   auth.token_model → personal_access_token::class
 *
 * The middleware classes in app/http/middlewares and in the modules are found on their own:
 * there is no need to list them here.
 */
class auth_service_provider extends service_provider
{
    /**
     * Registers the token_manager and the token model.
     */
    public function register(): void
    {
        container::set('auth.token_model', personal_access_token::class);
        container::set('auth.tokens', new token_manager());
    }

    /**
     * Finds and registers the middleware.
     */
    public function boot(): void
    {
        middleware_registry::discover();
    }
}
