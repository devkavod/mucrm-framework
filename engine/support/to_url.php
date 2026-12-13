<?php

namespace MUCRM\engine\support;

/**
 * URL de uma rota nomeada, devolvida pelo helper to(); pode ser usada como string.
 *
 *   <a href="<?= to('shop') ?>" class="<?= to('shop')->is_route('*') ? 'active' : '' ?>">
 */
final class to_url implements \Stringable, \JsonSerializable
{
    private readonly string $url;

    /**
     * @param string               $name   Nome da rota (ou caminho iniciado por '/').
     * @param array<string, mixed> $params Parâmetros da rota; os que sobram vão para a query string.
     */
    public function __construct(
        private readonly string $name,
        private readonly array $params = [],
    ) {
        $this->url = url_manager::route($name, $params);
    }

    /**
     * True se a request atual bate nesta URL, ou em qualquer rota extra.
     * `*` — esta URL e filhos (/shop marca /shop/items, não /shopping).
     * `admin.posts.*` — prefixo da URL da rota admin.posts.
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

    /** A URL completa. */
    public function __toString(): string
    {
        return $this->url;
    }

    /**
     * A URL assinada (ver url_signer): funciona sem login, só como foi gerada.
     *
     *   to('orders.approve', ['order' => 42])->signed(60);   // vale 60 minutos
     *   to('newsletter.leave', ['customer' => 7])->signed(); // sem prazo
     *
     * @param int|\DateTimeInterface|null $expires Minutos, uma data, ou null (sem prazo).
     */
    public function signed(int|\DateTimeInterface|null $expires = null): string
    {
        return url_signer::sign($this->url, $expires);
    }

    /** Em JSON (props do Inertia, respostas de API) vira a URL, não um objeto. */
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
