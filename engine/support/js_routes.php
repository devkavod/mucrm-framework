<?php

namespace MUCRM\engine\support;

use MUCRM\engine\eloquent\container;

/**
 * Named routes and asset URLs for JavaScript (to(), src(), ...).
 *
 * The page does not print the route list. The HTML only carries url and assets
 * (data-mucrm, on the Inertia div). Named routes go into the Vite bundle
 * (npm run dev and npm run build), and to() reads them from there. Nothing is declared by hand.
 */
final class js_routes
{
    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG
        | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR;

    /** Empty on purpose: the old root view calls js_routes() and must not list routes again. */
    public static function script(): string
    {
        return '';
    }

    /**
     * url and assets for this visit, without routes. Goes on the data-mucrm attribute.
     *
     * @return array{url: string, assets: array<string, string>}
     */
    public static function page(): array
    {
        $payload = self::payload();
        unset($payload['routes']);

        return $payload;
    }

    /** JSON of the bundle routes. An object, never a list: with no routes it is {}. */
    public static function client_json(): string
    {
        return json_encode((object) self::client_routes(), self::JSON_FLAGS);
    }

    /**
     * @return array{url: string, routes: object, assets: array<string, string>}
     */
    public static function payload(): array
    {
        $base = rtrim(url_manager::get_base_url(), '/');

        return [
            'url'    => $base,
            'routes' => (object) self::routes(),
            'assets' => [
                'public'   => $base,
                'resource' => $base . '/assets',
                'theme'    => self::theme_base($base),
                'modules'  => $base . '/modules',
                'storage'  => self::storage_base(),
            ],
        ];
    }

    /**
     * Public root of the default disk (public/uploads, R2, S3, ...), for JS storage_url().
     * A badly configured disk does not take the page down: uploads show the error.
     */
    private static function storage_base(): string
    {
        try {
            return storage::base_url();
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * name => {uri: '/servidores/{slug:string}', methods: ['GET']}. Every route with ->name().
     *
     * @return array<string, array{uri: string, methods: list<string>}>
     */
    public static function routes(): array
    {
        if (!container::has('router')) {
            return [];
        }

        $routes = [];

        foreach (container::get('router')->get_routes() as $method => $items) {
            foreach ((array) $items as $data) {
                $name = $data['name'] ?? null;
                $uri  = $data['uri'] ?? null;

                if (!is_string($name) || $name === '' || !is_string($uri) || $uri === '') {
                    continue;
                }

                $routes[$name] ??= ['uri' => $uri, 'methods' => []];

                if ($routes[$name]['uri'] === $uri && !in_array((string) $method, $routes[$name]['methods'], true)) {
                    $routes[$name]['methods'][] = (string) $method;
                }
            }
        }

        ksort($routes, SORT_STRING);

        return $routes;
    }

    /**
     * @return array<string, array{uri: string, methods: list<string>}>
     */
    public static function client_routes(): array
    {
        return self::routes();
    }

    private static function theme_base(string $base): string
    {
        $theme = function_exists('config') ? trim((string) config('system.theme', '')) : '';

        return $theme !== '' ? $base . '/themes/' . $theme . '/assets' : '';
    }
}
