<?php

namespace MUCRM\engine\support;

use MUCRM\engine\eloquent\container;

/**
 * Base URL, domain, and named-route URLs.
 */
class url_manager
{
    private static ?string $cachedBaseUrl = null;

    private static ?string $cachedDomain = null;

    /**
     * Full base URL of the application (with a trailing slash).
     * Uses system.url when it is set; otherwise detects it from the current request.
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

        // HTTPS and host take the trusted proxy into account (system.trusted_proxies).
        $protocol = \MUCRM\engine\http\trusted_proxy::is_secure() || (($_SERVER['SERVER_PORT'] ?? 80) == 443)
            ? 'https'
            : 'http';
        $host = \MUCRM\engine\http\trusted_proxy::host();

        return self::$cachedBaseUrl = "{$protocol}://{$host}" . self::base_path() . '/';
    }

    /**
     * The site's folder in the URL, with no trailing slash: '' at the domain root, '/loja' at
     * site.com.br/loja. It comes from the folder of public/index.php (SCRIPT_NAME).
     *
     * When the project-root .htaccess sends everything to public/ (hosting that will not
     * point the domain at public/), the script is /loja/public/index.php but the URL
     * stays /loja/produtos: in that case /public is dropped from the folder.
     *
     * @param array<string, mixed>|null $server $_SERVER (default) or another array, for tests.
     */
    public static function base_path(?array $server = null): string
    {
        $server ??= $_SERVER;

        // Backslashes become '/' before dirname (Linux does not treat them as separators) and
        // after it too (on Windows, dirname('/index.php') returns '\').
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
     * Path of the current request, without the site folder and without the query string:
     * '/', '/produtos', '/admin/entrar'. This is the path the router looks up.
     *
     * @param array<string, mixed>|null $server $_SERVER (default) or another array, for tests.
     */
    public static function request_path(?array $server = null): string
    {
        $server ??= $_SERVER;

        $path = self::uri_path($server);
        $base = self::base_path($server);

        if ($base !== '' && self::path_starts_with($path, $base)) {
            $path = substr($path, strlen($base));
        }

        // Server without URL rewriting: site.com.br/index.php/produtos
        if (self::path_starts_with($path, '/index.php')) {
            $path = substr($path, strlen('/index.php'));
        }

        return '/' . trim($path, '/');
    }

    /** REQUEST_URI path, decoded and without the query string. */
    private static function uri_path(array $server): string
    {
        $uri = (string) ($server['REQUEST_URI'] ?? '/');

        // Absolute form (http://host/path), used by some proxies.
        if (preg_match('#^[a-z][a-z0-9+.\-]*://#i', $uri)) {
            $uri = (string) (parse_url($uri, PHP_URL_PATH) ?? '/');
        }

        $uri = explode('?', $uri, 2)[0];

        return rawurldecode($uri === '' ? '/' : $uri);
    }

    /** $path is $prefix or sits inside it ('/loja/x' is in '/loja'; '/lojas' is not). */
    private static function path_starts_with(string $path, string $prefix): bool
    {
        return $path === $prefix || str_starts_with($path, $prefix . '/');
    }

    /**
     * Full host domain (cookies). Uses system.domain or the current host.
     * Subdomains count as a separate domain (for example sub.dominio.com.br ≠ dominio.com.br).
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
     * Drops the computed base URL and domain (for example after the configuration changes).
     */
    public static function reset_cache(): void
    {
        self::$cachedBaseUrl = null;
        self::$cachedDomain  = null;
    }

    /**
     * Is there a route with this name? For example the login middleware sends people to 'login'
     * when the project has that screen (php mucrm make:auth) and to home when it does not.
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
     * URL of a named route. Parameters whose name matches a {param} segment of the
     * route are inserted into the path; the rest go on the query string.
     *
     * @param string               $name   Route name or a path that starts with '/'.
     * @param array<string, mixed> $params Route parameters.
     * @return string Full URL, or '#route-{name}-not-found' when the route does not exist.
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
