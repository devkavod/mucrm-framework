<?php

namespace MUCRM\engine\http;

use MUCRM\engine\support\url_manager;

/**
 * CORS: rules that let a page on another domain (Vue app, mobile app, partner portal) call the API.
 * Without them, the browser blocks the call.
 *
 * Configured in config/cors.php (php mucrm publish:cors). Without the file, or with
 * 'paths' empty, nothing changes. The kernel handles it before the router:
 *
 *   - before some calls the browser asks for permission with an OPTIONS request (the
 *     "preflight"). On the paths in 'paths' it gets a 204 with the headers, and neither the
 *     handler nor the middleware runs;
 *   - on the other requests to those paths, the headers are added to the response.
 *
 * An origin (address of a site) that is not on the list does not get Access-Control-Allow-Origin,
 * and the browser blocks the call. With 'supports_credentials' => true (cookies allowed), the
 * header carries the origin itself, never '*'.
 *
 * The 'cors' middleware applies the same rules on a route outside 'paths'.
 */
final class cors
{
    /** Values used when config/cors.php does not set the key. */
    private const DEFAULTS = [
        'paths'                => [],
        'allowed_origins'      => [],
        'allowed_methods'      => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'],
        'allowed_headers'      => ['Content-Type', 'Authorization', 'X-Requested-With', 'X-Request-ID', 'Idempotency-Key'],
        'exposed_headers'      => [],
        'max_age'              => 600,
        'supports_credentials' => false,
    ];

    /**
     * Settings with the defaults applied; lists are always list<string>.
     *
     * @return array{paths: list<string>, allowed_origins: list<string>, allowed_methods: list<string>, allowed_headers: list<string>, exposed_headers: list<string>, max_age: int, supports_credentials: bool}
     */
    public static function settings(): array
    {
        $config = function_exists('config') ? config('cors') : null;
        $config = is_array($config) ? $config : [];

        $settings = [];

        foreach (self::DEFAULTS as $key => $default) {
            $value = $config[$key] ?? $default;

            $settings[$key] = match (true) {
                is_array($default) => self::string_list($value),
                is_int($default)   => max(0, (int) $value),
                default            => (bool) $value,
            };
        }

        $settings['allowed_methods'] = array_map('strtoupper', $settings['allowed_methods']);

        return $settings;
    }

    /**
     * Decides the CORS response for the request (sends nothing).
     *
     * @param array<string, mixed>      $server   $_SERVER (or a fake one in tests).
     * @param array<string, mixed>|null $settings Settings; null reads config/cors.php.
     * @param bool                      $anyPath  true ignores 'paths' (cors middleware on the route).
     * @return array{preflight: bool, status: int|null, headers: array<string, string>}|null
     *         null when this is not a CORS request for this app (no Origin, or outside 'paths').
     */
    public static function resolve(array $server, ?array $settings = null, bool $anyPath = false): ?array
    {
        $settings ??= self::settings();

        $origin = trim((string) ($server['HTTP_ORIGIN'] ?? ''));

        if ($origin === '') {
            return null;
        }

        if (!$anyPath && !self::path_matches(url_manager::request_path($server), $settings['paths'])) {
            return null;
        }

        $method    = strtoupper((string) ($server['REQUEST_METHOD'] ?? 'GET'));
        $preflight = $method === 'OPTIONS' && !empty($server['HTTP_ACCESS_CONTROL_REQUEST_METHOD']);

        // Vary tells caches (CDN, browser) not to give one origin's response to another.
        $headers = ['Vary' => $preflight ? 'Origin, Access-Control-Request-Method, Access-Control-Request-Headers' : 'Origin'];

        if (!self::origin_allowed($origin, $settings['allowed_origins'])) {
            return ['preflight' => $preflight, 'status' => $preflight ? 204 : null, 'headers' => $headers];
        }

        $credentials = $settings['supports_credentials'];
        $anyOrigin   = in_array('*', $settings['allowed_origins'], true);

        $headers['Access-Control-Allow-Origin'] = $anyOrigin && !$credentials ? '*' : $origin;

        if ($credentials) {
            $headers['Access-Control-Allow-Credentials'] = 'true';
        }

        if ($preflight) {
            $headers['Access-Control-Allow-Methods'] = in_array('*', $settings['allowed_methods'], true)
                ? strtoupper((string) $server['HTTP_ACCESS_CONTROL_REQUEST_METHOD'])
                : implode(', ', $settings['allowed_methods']);

            $requested = trim((string) ($server['HTTP_ACCESS_CONTROL_REQUEST_HEADERS'] ?? ''));
            $allowed   = in_array('*', $settings['allowed_headers'], true) ? $requested : implode(', ', $settings['allowed_headers']);

            if ($allowed !== '') {
                $headers['Access-Control-Allow-Headers'] = $allowed;
            }

            if ($settings['max_age'] > 0) {
                $headers['Access-Control-Max-Age'] = (string) $settings['max_age'];
            }

            return ['preflight' => true, 'status' => 204, 'headers' => $headers];
        }

        if ($settings['exposed_headers'] !== []) {
            $headers['Access-Control-Expose-Headers'] = implode(', ', $settings['exposed_headers']);
        }

        return ['preflight' => false, 'status' => null, 'headers' => $headers];
    }

    /**
     * Called by the kernel before the router. Sends the headers and, on a preflight,
     * the 204: returns true so the kernel stops the request.
     */
    public static function intercept(?array $server = null): bool
    {
        $result = self::resolve($server ?? $_SERVER);

        return $result !== null && self::emit($result);
    }

    /**
     * Sends the result of resolve(). true when it was a preflight (response finished).
     *
     * @param array{preflight: bool, status: int|null, headers: array<string, string>} $result
     */
    public static function emit(array $result): bool
    {
        if (!headers::sent()) {
            foreach ($result['headers'] as $name => $value) {
                // Vary is added to the one that already exists; the other headers replace the old value.
                headers::set($name . ': ' . $value, $name !== 'Vary');
            }

            if ($result['status'] !== null) {
                status::send($result['status']);
            }
        }

        return $result['preflight'];
    }

    /**
     * 'api/*' matches /api and everything under it; '*' matches any path; without '*', only the exact path.
     *
     * @param list<string> $patterns
     */
    public static function path_matches(string $path, array $patterns): bool
    {
        $path = trim($path, '/');

        foreach ($patterns as $pattern) {
            $pattern = trim($pattern, '/');

            if ($pattern === '*') {
                return true;
            }

            if (str_ends_with($pattern, '/*') && ($path === substr($pattern, 0, -2))) {
                return true;
            }

            $regex = '#^' . str_replace('\*', '.*', preg_quote($pattern, '#')) . '$#i';

            if (preg_match($regex, $path)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Origin on the list: equal (case-insensitive, no trailing slash), '*', or a
     * subdomain wildcard such as 'https://*.example.com'.
     *
     * @param list<string> $allowed
     */
    public static function origin_allowed(string $origin, array $allowed): bool
    {
        $origin = strtolower(rtrim($origin, '/'));

        foreach ($allowed as $entry) {
            $entry = strtolower(rtrim(trim($entry), '/'));

            if ($entry === '*' || $entry === $origin) {
                return true;
            }

            if (str_contains($entry, '*')) {
                // '*' covers only that part of the address: 'https://*.example.com' does not accept 'https://example.com.evil.io'.
                $regex = '#^' . str_replace('\*', '[a-z0-9-]+(\.[a-z0-9-]+)*', preg_quote($entry, '#')) . '$#';

                if (preg_match($regex, $origin)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private static function string_list(mixed $value): array
    {
        if (is_string($value)) {
            $value = explode(',', $value);
        }

        return array_values(array_filter(
            array_map(static fn ($item): string => trim((string) $item), (array) $value),
            static fn (string $item): bool => $item !== ''
        ));
    }
}
