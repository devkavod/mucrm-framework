<?php

namespace MUCRM\engine\support;

use MUCRM\engine\eloquent\container;

/**
 * URL base, domínio e URLs de rotas nomeadas.
 */
class url_manager
{
    private static ?string $cachedBaseUrl = null;

    private static ?string $cachedDomain = null;

    /**
     * URL base completa da aplicação (com barra final).
     * Usa system.url quando definido; caso contrário detecta via requisição atual.
     */
    public static function get_base_url(): string
    {
        if (self::$cachedBaseUrl !== null) {
            return self::$cachedBaseUrl;
        }

        $configured = trim((string) config('system.url', ''));

        if ($configured !== '') {
            return self::$cachedBaseUrl = rtrim($configured, '/') . '/';
        }

        if (php_sapi_name() === 'cli') {
            return self::$cachedBaseUrl = 'http://127.0.0.1/';
        }

        // HTTPS e host consideram o proxy confiável (system.trusted_proxies).
        $protocol = \MUCRM\engine\http\trusted_proxy::is_secure() || (($_SERVER['SERVER_PORT'] ?? 80) == 443)
            ? 'https'
            : 'http';
        $host = \MUCRM\engine\http\trusted_proxy::host();

        return self::$cachedBaseUrl = "{$protocol}://{$host}" . self::base_path() . '/';
    }

    /**
     * Pasta do site na URL, sem barra no fim: '' na raiz do domínio, '/loja' em
     * site.com.br/loja. Vem da pasta do public/index.php (SCRIPT_NAME).
     *
     * Quando o .htaccess da raiz do projeto desvia tudo para public/ (hospedagem que não
     * deixa apontar o domínio para public/), o script é /loja/public/index.php mas a URL
     * continua /loja/produtos: nesse caso o /public sai da pasta.
     *
     * @param array<string, mixed>|null $server $_SERVER (padrão) ou outro, para testes.
     */
    public static function base_path(?array $server = null): string
    {
        $server ??= $_SERVER;

        // Barras invertidas viram '/' antes do dirname (no Linux ele não as reconhece) e
        // depois também (no Windows, dirname('/index.php') devolve '\').
        $script = str_replace('\\', '/', (string) ($server['SCRIPT_NAME'] ?? '/index.php'));
        $base   = rtrim(str_replace('\\', '/', dirname($script)), '/');

        if ($base === '.') {
            $base = '';
        }

        if (str_ends_with($base, '/public') && !self::path_starts_with(self::uri_path($server), $base)) {
            $base = substr($base, 0, -strlen('/public'));
        }

        return $base;
    }

    /**
     * Caminho da requisição atual, sem a pasta do site e sem query string:
     * '/', '/produtos', '/admin/entrar'. É o caminho que o roteador procura.
     *
     * @param array<string, mixed>|null $server $_SERVER (padrão) ou outro, para testes.
     */
    public static function request_path(?array $server = null): string
    {
        $server ??= $_SERVER;

        $path = self::uri_path($server);
        $base = self::base_path($server);

        if ($base !== '' && self::path_starts_with($path, $base)) {
            $path = substr($path, strlen($base));
        }

        // Servidor sem reescrita de URL: site.com.br/index.php/produtos
        if (self::path_starts_with($path, '/index.php')) {
            $path = substr($path, strlen('/index.php'));
        }

        return '/' . trim($path, '/');
    }

    /** Caminho do REQUEST_URI, decodificado e sem query string. */
    private static function uri_path(array $server): string
    {
        $uri = (string) ($server['REQUEST_URI'] ?? '/');

        // Forma absoluta (http://host/caminho), usada por alguns proxies.
        if (preg_match('#^[a-z][a-z0-9+.\-]*://#i', $uri)) {
            $uri = (string) (parse_url($uri, PHP_URL_PATH) ?? '/');
        }

        $uri = explode('?', $uri, 2)[0];

        return rawurldecode($uri === '' ? '/' : $uri);
    }

    /** $path é $prefix ou fica dentro dele ('/loja/x' está em '/loja'; '/lojas' não). */
    private static function path_starts_with(string $path, string $prefix): bool
    {
        return $path === $prefix || str_starts_with($path, $prefix . '/');
    }

    /**
     * Domínio completo do host (cookies). Usa system.domain ou o host atual.
     * Subdomínios contam como domínio separado (ex.: sub.dominio.com.br ≠ dominio.com.br).
     */
    public static function get_domain(): string
    {
        if (self::$cachedDomain !== null) {
            return self::$cachedDomain;
        }

        $configured = trim((string) config('system.domain', ''));

        if ($configured !== '') {
            return self::$cachedDomain = $configured;
        }

        $host = \MUCRM\engine\http\trusted_proxy::host();
        $host = strtolower(preg_replace('/:\d+$/', '', $host) ?? $host);

        return self::$cachedDomain = $host;
    }

    /**
     * Descarta a URL base e o domínio calculados (ex.: após alterar a configuração).
     */
    public static function reset_cache(): void
    {
        self::$cachedBaseUrl = null;
        self::$cachedDomain  = null;
    }

    /**
     * Existe uma rota com este nome? Ex.: o middleware de login manda para 'login'
     * quando o projeto tem a tela (php mucrm make:auth) e para a home quando não tem.
     */
    public static function has_route(string $name): bool
    {
        foreach (container::get('router')->get_routes() as $items) {
            foreach ($items as $data) {
                if (($data['name'] ?? null) === $name) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * URL de uma rota nomeada. Parâmetros com o mesmo nome de um trecho {param} da
     * rota são inseridos no caminho; os demais vão para a query string.
     *
     * @param string               $name   Nome da rota ou caminho iniciado por '/'.
     * @param array<string, mixed> $params Parâmetros da rota.
     * @return string URL completa, ou '#route-{nome}-not-found' se a rota não existir.
     */
    public static function route(string $name, array $params = []): string
    {
        $uri          = $name;
        $isNamedRoute = false;

        $router = container::get('router');
        $routes = $router->get_routes();

        foreach ($routes as $method => $items) {
            foreach ($items as $pattern => $data) {
                if (isset($data['name']) && $data['name'] === $name) {
                    $uri          = $data['uri'];
                    $isNamedRoute = true;

                    break 2;
                }
            }
        }

        if (!$isNamedRoute && !str_starts_with($name, '/')) {
            return "#route-{$name}-not-found";
        }

        $queryParams = $params;

        foreach ($params as $key => $value) {
            if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $key)) {
                continue;
            }

            $safeValue  = rawurlencode((string) $value);
            $escapedKey = preg_quote($key, '/');
            $newUri     = preg_replace('/\{' . $escapedKey . '(?::.*?)?\}/', $safeValue, $uri);

            if ($newUri !== $uri) {
                $uri = $newUri;
                unset($queryParams[$key]);
            }
        }

        $url = rtrim(self::get_base_url(), '/') . '/' . ltrim($uri, '/');

        if (!empty($queryParams)) {
            $url .= '?' . http_build_query($queryParams);
        }

        return $url;
    }
}
