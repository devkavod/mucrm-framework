<?php

namespace MUCRM\engine\support;

use MUCRM\engine\eloquent\container;

/**
 * Rotas nomeadas e endereços de assets para o JavaScript (route(), src(), ...).
 *
 *   <?= js_routes() ?>   →   <script>window.MUCRM = {url, routes, assets}</script>
 *
 * As rotas vêm do router, já registradas: nada é declarado à mão. Para não
 * expor rotas (ex.: do painel), filtre em config/inertia.php:
 *
 *   'routes' => ['except' => ['admin.*']]   // ou ['only' => ['home', 'shop.*']]
 */
final class js_routes
{
    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG
        | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR;

    public static function script(): string
    {
        return '<script>window.MUCRM=' . json_encode(self::payload(), self::JSON_FLAGS) . ';</script>';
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
                'public'   => $base . '/public',
                'resource' => $base . '/public/assets',
                'theme'    => self::theme_base($base),
                'modules'  => $base . '/app/modules',
            ],
        ];
    }

    /**
     * nome => {uri: '/servidores/{slug:string}', methods: ['GET']}, já filtradas
     * por inertia.routes.
     *
     * @return array<string, array{uri: string, methods: list<string>}>
     */
    public static function routes(): array
    {
        if (!container::has('router')) {
            return [];
        }

        $only   = self::patterns('inertia.routes.only');
        $except = self::patterns('inertia.routes.except');
        $routes = [];

        foreach (container::get('router')->get_routes() as $method => $items) {
            foreach ((array) $items as $data) {
                $name = $data['name'] ?? null;
                $uri  = $data['uri'] ?? null;

                if (!is_string($name) || $name === '' || !is_string($uri) || $uri === '') {
                    continue;
                }

                if (($only !== [] && !self::matches($name, $only)) || self::matches($name, $except)) {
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

    /** @return list<string> */
    private static function patterns(string $key): array
    {
        $value = function_exists('config') ? config($key, []) : [];

        return array_values(array_filter(array_map('strval', (array) $value), static fn (string $p) => $p !== ''));
    }

    /** @param list<string> $patterns  'admin.*' casa com admin.servers.index. */
    private static function matches(string $name, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            $regex = '/^' . str_replace('\*', '.*', preg_quote($pattern, '/')) . '$/';

            if (preg_match($regex, $name)) {
                return true;
            }
        }

        return false;
    }

    private static function theme_base(string $base): string
    {
        $theme = function_exists('config') ? trim((string) config('system.theme', '')) : '';

        return $theme !== '' ? $base . '/themes/' . $theme . '/assets' : '';
    }
}
