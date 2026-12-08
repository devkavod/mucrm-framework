<?php

namespace MUCRM\engine\support;

use MUCRM\engine\eloquent\container;

/**
 * Rotas nomeadas e endereços de assets para o JavaScript (to(), src(), ...).
 *
 *   <?= js_routes() ?>   →   <script>window.MUCRM = {url, routes, assets}</script>
 *
 * As rotas vêm do router, já registradas: nada é declarado à mão. Para não
 * expor rotas (ex.: do painel), filtre em config/inertia.php:
 *
 *   'routes' => ['except' => ['admin.*']]   // ou ['only' => ['home', 'shop.*']]
 *
 * O except esconde as rotas só das páginas de fora da área: com 'admin.*', a loja
 * não recebe as rotas admin.*, e as páginas do painel (rota admin.*) recebem.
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

        $only    = self::patterns('inertia.routes.only');
        $except  = self::patterns('inertia.routes.except');
        $current = self::current_route_name();
        $routes  = [];

        foreach (container::get('router')->get_routes() as $method => $items) {
            foreach ((array) $items as $data) {
                $name = $data['name'] ?? null;
                $uri  = $data['uri'] ?? null;

                if (!is_string($name) || $name === '' || !is_string($uri) || $uri === '') {
                    continue;
                }

                if (($only !== [] && !self::matches($name, $only)) || self::hidden($name, $except, $current)) {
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
     * Chave da lista de rotas desta página, para a versão do Inertia. Vazia sem except
     * (a lista é a mesma em todo o site). Com except, a loja e o painel têm listas
     * diferentes: a chave muda e a visita que cruza de uma área para a outra recarrega
     * a página inteira, já com as rotas da área nova.
     */
    public static function version_key(): string
    {
        if (self::patterns('inertia.routes.except') === []) {
            return '';
        }

        return substr(md5(implode(',', array_keys(self::routes()))), 0, 8);
    }

    /**
     * Rota que o except tira desta página: um padrão casa com ela e não casa com a
     * rota atual (que é de outra área).
     *
     * @param list<string> $except
     */
    private static function hidden(string $name, array $except, ?string $current): bool
    {
        foreach ($except as $pattern) {
            if (self::matches($name, [$pattern]) && ($current === null || !self::matches($current, [$pattern]))) {
                return true;
            }
        }

        return false;
    }

    /** Nome da rota que atende a requisição (null fora de uma rota com nome). */
    private static function current_route_name(): ?string
    {
        $router = container::get('router');

        return method_exists($router, 'current_route_name') ? $router->current_route_name() : null;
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
