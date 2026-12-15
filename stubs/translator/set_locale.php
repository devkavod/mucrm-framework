<?php

namespace MUCRM\http\middlewares;

use MUCRM\engine\http\middleware\middleware;
use MUCRM\engine\support\translator;

/**
 * Applies the session language, or keeps the one from config/system.php.
 *
 * Registered globally in bootstrap/app.php.
 */
class set_locale extends middleware
{
    protected string $alias = 'locale';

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
