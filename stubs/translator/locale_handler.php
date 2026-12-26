<?php

namespace MUCRM\http\web\handlers;

use MUCRM\engine\support\translator;
use MUCRM\http\handler;

/**
 * Switches the site language (session) and sends the user back to the page they came from.
 */
class locale_handler extends handler
{
    /** Saves the language in the session, when it is one of the site's, and goes back to the page. */
    public function switch(string $locale): void
    {
        $return = intended_url(to('home'));

        if (!translator::is_valid_locale($locale) || !in_array($locale, translator::available_locales(), true)) {
            redirect($return);

            return;
        }

        $_SESSION['locale'] = $locale;
        translator::set_locale($locale);

        redirect($return);
    }
}
