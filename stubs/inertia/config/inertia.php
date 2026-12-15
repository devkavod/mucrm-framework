<?php

/**
 * Inertia (Vue or React). Published by "php mucrm publish:inertia". Without this file,
 * the same defaults below still apply.
 *
 * There is no middleware to register. Every page already receives errors, auth (one entry
 * per signed-in guard: auth.user, auth.admin...), app.name, locale, and fallbackLocale.
 *
 * Docs: https://mucrm.com.br/docs
 */

return [
    // Props every page receives, on top of the built-in ones. In Vue: usePage().props.store.
    //
    // Always use fn () => ...: the value is computed when the page is rendered.
    // Without fn, it would run when the config loads, on every request (the CLI and
    // php mucrm migrate included), before every config has been read, and a production
    // cache:compile would freeze that moment's value forever.
    //
    //   'store' => fn () => [
    //       'name'     => config('app.server.name'),
    //       'whatsapp' => config('app.store.whatsapp'),
    //   ],
    //   'menu' => fn () => category::menu(),   // use MUCRM\shared\models\category; at the top
    'shared' => [
        // locale and fallbackLocale already come from the engine; availableLocales feeds the switcher.
        'availableLocales' => fn () => \MUCRM\engine\support\translator::available_locales(),
    ],

    // Root view for the first visit: themes/{theme}/app.mucrm.php (if it is missing, the
    // default theme's view, then the framework's).
    'root_view' => 'app',
];
