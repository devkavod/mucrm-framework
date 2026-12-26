<?php

namespace MUCRM\engine\support;

/**
 * Address of a named route, returned by the to() helper. You can print it like text.
 *
 *   <a href="<?= to('shop') ?>" class="<?= to('shop')->is_route('*') ? 'active' : '' ?>">
 */
final class to_url implements \Stringable, \JsonSerializable
{
    private readonly string $url;

    /**
     * @param string               $name   Route name (or a path that starts with '/').
     * @param array<string, mixed> $params Route parameters; the ones the route does not have go after the "?".
     */
    public function __construct(
        private readonly string $name,
        private readonly array $params = [],
    ) {
        $this->url = url_manager::route($name, $params);
    }

    /**
     * Tells whether the current page is this address, or one of the given routes. Useful to mark
     * the active menu item.
     *
     *   is_route()                  this address only
     *   is_route('*')               also what is inside it: /shop matches /shop/items, not /shopping
     *   is_route('admin.posts.*')   also the address of the admin.posts route and what is inside it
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

    /** The full address, as text. */
    public function __toString(): string
    {
        return $this->url;
    }

    /**
     * Adds a signature to the address (see url_signer): it opens without login, and any change to
     * it makes it stop working.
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

    /** In JSON (Inertia props, API answers) this becomes the address as text. */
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
