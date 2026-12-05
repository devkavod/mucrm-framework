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

        $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['SERVER_PORT'] ?? 80) == 443)
            ? 'https'
            : 'http';
        $host       = $_SERVER['HTTP_HOST'] ?? 'localhost';
        $scriptPath = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? ''), '/\\');

        return self::$cachedBaseUrl = rtrim("{$protocol}://{$host}{$scriptPath}", '/') . '/';
    }

    /**
     * Domínio completo do host (cookies, licença). Usa system.domain ou o host atual.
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

        $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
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
