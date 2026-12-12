<?php

namespace MUCRM\engine\support;

use MUCRM\engine\eloquent\container;

/**
 * Rotas nomeadas e endereços de assets para o JavaScript (to(), src(), ...).
 *
 * A página não imprime a lista de rotas. O HTML só leva url e assets
 * (data-mucrm, no div do Inertia). As rotas nomeadas vão para o bundle do Vite
 * (no npm run dev e no npm run build), e o to() lê de lá. Nada é declarado à mão.
 */
final class js_routes
{
    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG
        | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR;

    /** Vazio de propósito: a root view antiga chama js_routes() e não pode voltar a listar rotas. */
    public static function script(): string
    {
        return '';
    }

    /**
     * url e assets da visita, sem rotas. Vai no atributo data-mucrm.
     *
     * @return array{url: string, assets: array<string, string>}
     */
    public static function page(): array
    {
        $payload = self::payload();
        unset($payload['routes']);

        return $payload;
    }

    /** JSON das rotas do bundle. Objeto, nunca lista: sem rotas fica {}. */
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
     * Raiz pública do disco padrão (public/uploads, R2, S3...), para o storage_url() do JS.
     * Um disco mal configurado não derruba a página: os uploads mostram o erro.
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
     * nome => {uri: '/servidores/{slug:string}', methods: ['GET']}. Toda rota com ->name().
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
