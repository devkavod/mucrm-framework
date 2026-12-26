<?php

namespace MUCRM\engine\support;

use MUCRM\engine\eloquent\container;

/**
 * Gives JavaScript the named routes and file addresses that to(), src()... need.
 *
 * The page does not print the route list. The HTML only carries url and assets
 * (data-mucrm, on the Inertia div). Named routes go into the Vite bundle
 * (npm run dev and npm run build), and to() reads them from there. Nothing is declared by hand.
 */
final class js_routes
{
    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG
        | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR;

    /** Returns nothing on purpose: a root view that calls js_routes() must not print the route list. */
    public static function script(): string
    {
        return '';
    }

    /**
     * Returns the site address and the file addresses for this visit, without the routes. Goes in
     * the data-mucrm attribute.
     *
     * @return array{url: string, assets: array<string, string>}
     */
    public static function page(): array
    {
        $payload = self::payload();
        unset($payload['routes']);

        return $payload;
    }

    /** Routes as JSON, for the Vite files. With no routes it is {}, never []. */
    public static function client_json(): string
    {
        return json_encode((object) self::client_routes(), self::JSON_FLAGS);
    }

    /**
     * Returns everything together: site address, named routes, and file addresses.
     *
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
     * Public address of the default disk (public/uploads, R2, S3, ...), for storage_url() in JavaScript.
     * A disk with wrong settings does not break the page: the error shows up on upload.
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
     * Lists every route that has ->name(): name => {uri: '/customers/{slug:string}', methods: ['GET']}.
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
     * Routes that JavaScript may use: all of the named ones.
     *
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
