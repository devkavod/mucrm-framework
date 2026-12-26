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
    // Props (data) that every page receives, together with the framework's. In Vue: usePage().props.store.
    //
    // Always use fn () => ...: the value is then calculated when the page is shown.
    // Without fn, it would be calculated when the config is loaded, on every request and
    // command (php mucrm migrate, for example), before the other config files are ready. In
    // production, cache:compile would save that value and it would never change.
    //
    //   'store' => fn () => [
    //       'name'     => config('app.server.name'),
    //       'whatsapp' => config('app.store.whatsapp'),
    //   ],
    //   'menu' => fn () => category::menu(),   // use MUCRM\shared\models\category; at the top
    'shared' => [
        // locale and fallbackLocale already come from the framework; availableLocales is for the language menu.
        'availableLocales' => fn () => \MUCRM\engine\support\translator::available_locales(),
    ],

    // View (HTML) of the first visit: themes/{theme}/app.mucrm.php (if it is missing, the
    // default theme's view, then the framework's).
    'root_view' => 'app',
];
