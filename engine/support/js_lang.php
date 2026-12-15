<?php

namespace MUCRM\engine\support;

/**
 * Inline bootstrap of the MUCRM Translator catalogs for the frontend.
 *
 * Goes in the root view before the Vite bundle so t() works on the first paint
 * without flashing raw keys (home.hero.title, …).
 *
 * Only the current + fallback locales are embedded — not the full set of languages.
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
