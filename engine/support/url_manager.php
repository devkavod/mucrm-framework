<?php

namespace MUCRM\engine\support;

use MUCRM\engine\eloquent\container;

/**
 * Works out the addresses of the site: base URL, domain, and the URL of each named route.
 */
class url_manager
{
    private static ?string $cachedBaseUrl = null;

    private static ?string $cachedDomain = null;

    /**
     * Returns the address of the site, with a slash at the end.
     * Uses system.url when it is set; otherwise finds it by the current request.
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

        // Behind a trusted proxy (system.trusted_proxies), HTTPS and host come from what it informed.
        $protocol = \MUCRM\engine\http\trusted_proxy::is_secure() || (($_SERVER['SERVER_PORT'] ?? 80) == 443)
            ? 'https'
            : 'http';
        $host = \MUCRM\engine\http\trusted_proxy::host();

        return self::$cachedBaseUrl = "{$protocol}://{$host}" . self::base_path() . '/';
    }

    /**
     * Returns the site's folder in the URL, with no trailing slash: '' at the domain root, '/loja' at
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

        // Use only '/': Linux does not see '\' as a separator, and on Windows dirname('/index.php')
        // returns '\'.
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
     * Returns the path of the current request, without the site folder and what comes after the "?":
     * '/', '/produtos', '/admin/login'. This is the path the router looks up.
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

        // Server that does not hide index.php: site.com.br/index.php/produtos
        if (self::path_starts_with($path, '/index.php')) {
            $path = substr($path, strlen('/index.php'));
        }

        return '/' . trim($path, '/');
    }

    /**
     * Tells whether the path is inside /api. Upper or lower case does not matter, as in the routes:
     * /API/orders is the same route as /api/orders.
     *
     * @param string|null $path Default: the path of the current request.
     */
    public static function is_api_path(?string $path = null): bool
    {
        $path = strtolower($path ?? self::request_path());

        return $path === '/api' || str_starts_with($path, '/api/');
    }

    /**
     * Tells whether an address is on this same site, so it is safe to redirect to it. Accepts a
     * path (/orders) or an http(s) URL on the same host.
     *
     * Browsers read '\' as '/' and ignore tabs and line breaks, so an address with those
     * characters is refused; user@host too.
     */
    public static function is_same_site(string $url): bool
    {
        if ($url === '' || preg_match('/[\x00-\x20\x7f\\\\]/', $url) === 1 || str_starts_with($url, '//')) {
            return false;
        }

        if ($url[0] === '/') {
            return true;
        }

        $parts = preg_match('#^https?://#i', $url) === 1 ? parse_url($url) : false;

        if ($parts === false || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        $current = parse_url(self::get_base_url(), PHP_URL_HOST) ?: 'localhost';

        return strcasecmp((string) ($parts['host'] ?? ''), (string) $current) === 0;
    }

    /**
     * Throws an error when system.url is empty and a link is about to go in an email. Without it,
     * the site address would come from the request: someone could ask for "forgot password" with
     * another Host, and the email would take the token to their site. Local development and the
     * CLI are not checked.
     *
     * @param string $purpose What needs the address; goes in the error message.
     * @param string $sapi How PHP is running; another value only in tests.
     * @throws \RuntimeException
     */
    public static function require_fixed_url(string $purpose, string $sapi = PHP_SAPI): void
    {
        if ($sapi !== 'cli' && self::address_is_missing()) {
            throw new \RuntimeException("{$purpose} precisa do endereço do site: preencha APP_URL no .env (ex.: https://www.seusite.com.br).");
        }
    }

    /** Tells whether a published site has no address (system.url). On the developer's machine it is not needed. */
    public static function address_is_missing(): bool
    {
        return trim((string) config('system.url', '')) === '' && (config('system.environment') ?: 'production') !== 'local';
    }

    /** Returns the path of the request, decoded and without what comes after the "?". */
    private static function uri_path(array $server): string
    {
        $uri = (string) ($server['REQUEST_URI'] ?? '/');

        // Some proxies send the whole address (http://host/path).
        if (preg_match('#^[a-z][a-z0-9+.\-]*://#i', $uri)) {
            $uri = (string) (parse_url($uri, PHP_URL_PATH) ?? '/');
        }

        $uri = explode('?', $uri, 2)[0];

        return rawurldecode($uri === '' ? '/' : $uri);
    }

    /** Tells whether $path is $prefix or is inside it ('/loja/x' is in '/loja'; '/lojas' is not). */
    private static function path_starts_with(string $path, string $prefix): bool
    {
        return $path === $prefix || str_starts_with($path, $prefix . '/');
    }

    /**
     * Returns the domain, used in cookies: system.domain or the host of the request.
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
     * Forgets the base URL and domain already found (for example after the configuration changes).
     */
    public static function reset_cache(): void
    {
        self::$cachedBaseUrl = null;
        self::$cachedDomain  = null;
    }

    /**
     * Tells whether there is a route with this name. For example, the login middleware sends people to 'login'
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
     * Returns the URL of a named route. Parameters that match a {param} of the
     * route go in the path; the others go after the "?" (query string).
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

            $escapedKey = preg_quote($key, '/');

            // An empty optional parameter is the same as not giving it.
            if (($value === null || $value === '') && preg_match('/\{' . $escapedKey . '(?::\w+)?\?\}/', $uri) === 1) {
                unset($queryParams[$key]);

                continue;
            }

            $safeValue  = rawurlencode((string) $value);
            $newUri     = preg_replace('/\{' . $escapedKey . '(?::.*?)?\??\}/', $safeValue, $uri);

            if ($newUri !== $uri) {
                $uri = $newUri;
                unset($queryParams[$key]);
            }
        }

        // Optional parameters ({page?}) that were not given leave the address.
        if ($isNamedRoute) {
            $uri = (string) preg_replace('~/?\{\w+(?::\w+)?\?\}~', '', $uri);
        }

        $url = rtrim(self::get_base_url(), '/') . '/' . ltrim($uri, '/');

        if (!empty($queryParams)) {
            $url .= '?' . http_build_query($queryParams);
        }

        return $url;
    }
}
