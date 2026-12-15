<?php

namespace MUCRM\engine\support;

/**
 * URL of a named route, returned by the to() helper; usable as a string.
 *
 *   <a href="<?= to('shop') ?>" class="<?= to('shop')->is_route('*') ? 'active' : '' ?>">
 */
final class to_url implements \Stringable, \JsonSerializable
{
    private readonly string $url;

    /**
     * @param string               $name   Route name (or a path that starts with '/').
     * @param array<string, mixed> $params Route parameters; leftovers go on the query string.
     */
    public function __construct(
        private readonly string $name,
        private readonly array $params = [],
    ) {
        $this->url = url_manager::route($name, $params);
    }

    /**
     * True when the current request matches this URL, or any extra route.
     * `*` — this URL and its children (/shop matches /shop/items, not /shopping).
     * `admin.posts.*` — prefix of the admin.posts route URL.
     */
    public function is_route(string ...$routes): bool
    {
        $current = self::current_path();
        $prefix  = in_array('*', $routes, true);

        if (self::matches($current, self::normalize($this->url), $prefix)) {
            return true;
        }

        foreach ($routes as $route) {
            if ($route === '*') {
                continue;
            }

            $child  = str_ends_with($route, '.*');
            $name   = $child ? substr($route, 0, -2) : $route;
            $params = $name === $this->name ? $this->params : [];
            $target = self::normalize(url_manager::route($name, $params));

            if (self::matches($current, $target, $child)) {
                return true;
            }
        }

        return false;
    }

    /** The full URL. */
    public function __toString(): string
    {
        return $this->url;
    }

    /**
     * The signed URL (see url_signer): works without login, only as it was generated.
     *
     *   to('orders.approve', ['order' => 42])->signed(60);   // valid for 60 minutes
     *   to('newsletter.leave', ['customer' => 7])->signed(); // no expiry
     *
     * @param int|\DateTimeInterface|null $expires Minutes, a date, or null (no expiry).
     */
    public function signed(int|\DateTimeInterface|null $expires = null): string
    {
        return url_signer::sign($this->url, $expires);
    }

    /** In JSON (Inertia props, API responses) this becomes the URL, not an object. */
    public function jsonSerialize(): string
    {
        return $this->url;
    }

    private static function current_path(): string
    {
        return self::normalize((string) ($_SERVER['REQUEST_URI'] ?? '/'));
    }

    private static function normalize(string $url): string
    {
        $path = parse_url($url, PHP_URL_PATH);

        if (!is_string($path) || $path === '') {
            return '/';
        }

        $path = '/' . trim(str_replace('\\', '/', $path), '/');

        return $path === '/' ? '/' : rtrim($path, '/');
    }

    private static function matches(string $current, string $target, bool $prefix): bool
    {
        if ($current === $target) {
            return true;
        }

        if (!$prefix || $target === '/') {
            return false;
        }

        return str_starts_with($current . '/', $target . '/');
    }
}
