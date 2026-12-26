<?php

namespace MUCRM\engine\support;

/**
 * Sends the translated texts to JavaScript, in a <script> tag of the page.
 *
 * It goes in the root view before the Vite files. This way t() already has the texts when the
 * page appears, and the visitor never sees the raw key (home.hero.title, …).
 *
 * Only the current language and the fallback one (used when a text is missing) are sent, not all of them.
 */
final class js_lang
{
    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG
        | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR;

    /** <script>window.__MUCRM_TRANSLATOR__={…}</script> */
    public static function script(): string
    {
        $locale   = translator::get_locale();
        $fallback = translator::get_fallback();
        $catalogs = [
            $locale => translator::catalog($locale),
        ];

        if ($fallback !== $locale) {
            $catalogs[$fallback] = translator::catalog($fallback);
        }

        $json = json_encode([
            'locale'         => $locale,
            'fallbackLocale' => $fallback,
            'catalogs'       => $catalogs,
        ], self::JSON_FLAGS);

        return '<script>window.__MUCRM_TRANSLATOR__=' . $json . ';</script>';
    }
}
