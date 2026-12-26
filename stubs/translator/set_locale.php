<?php

namespace MUCRM\http\middlewares;

use MUCRM\engine\http\middleware\middleware;
use MUCRM\engine\support\translator;

/**
 * On each request, applies the language saved in the session, or keeps the one from config/system.php.
 *
 * Registered globally in bootstrap/app.php.
 */
class set_locale extends middleware
{
    protected string $alias = 'locale';

    /** Applies the language and lets the request continue. */
    public function handle(): bool
    {
        $locale = $_SESSION['locale'] ?? null;

        if (is_string($locale) && translator::is_valid_locale($locale)) {
            $allowed = translator::available_locales();

            if ($allowed === [] || in_array($locale, $allowed, true)) {
                translator::set_locale($locale);
            }
        }

        return true;
    }
}
