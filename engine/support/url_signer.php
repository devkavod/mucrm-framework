<?php

namespace MUCRM\engine\support;

/**
 * Signed URL: a link that works without login, only in the form it was generated,
 * and only until its expiry if one was set. Use it to approve an order from email,
 * unsubscribe from a newsletter, or download an invoice.
 *
 *   $link = to('orders.approve', ['order' => 42])->signed(60);   // valid for 60 minutes
 *   // https://empresa.com.br/orders/42/aprovar?expires=1765000000&signature=9f2c...
 *
 *   uri::get('/orders/{order}/approve', [...])->middleware('signed');
 *
 * The signature is a code (HMAC-SHA256) calculated from the path and query with the app key. The
 * host is left out, so it still works behind a proxy and on more than one domain. Changing any
 * parameter, the expiry, or the signature itself invalidates the link.
 */
final class url_signer
{
    public const SIGNATURE = 'signature';
    public const EXPIRES   = 'expires';

    /**
     * Adds the signature to the URL, and the expiry time when there is one.
     *
     * @param int|\DateTimeInterface|null $expires Minutes from now, a date, or null (no expiry).
     */
    public static function sign(string $url, int|\DateTimeInterface|null $expires = null, ?int $now = null): string
    {
        [$base, $query] = self::split($url);

        // If the URL was already signed, remove the old signature and expiry first.
        $query = self::without($query, [self::SIGNATURE, self::EXPIRES]);

        $expiresAt = self::expires_at($expires, $now ?? time());

        if ($expiresAt !== null) {
            $query[] = self::EXPIRES . '=' . $expiresAt;
        }

        $unsigned = self::join($base, $query);
        $query[]  = self::SIGNATURE . '=' . self::hash(self::relative($unsigned));

        return self::join($base, $query);
    }

    /**
     * Tells whether the URL has a valid signature and has not expired.
     */
    public static function valid(string $url, ?int $now = null): bool
    {
        return self::check($url, $now) === true;
    }

    /**
     * Returns true, or why the URL was refused: 'missing', 'invalid', or 'expired'.
     */
    public static function check(string $url, ?int $now = null): bool|string
    {
        [$base, $query] = self::split($url);

        $signature = null;
        $expires   = null;
        $rest      = [];

        foreach ($query as $pair) {
            $name = rawurldecode(explode('=', $pair, 2)[0]);

            if ($name === self::SIGNATURE) {
                // Two signatures: someone changed the URL by hand.
                if ($signature !== null) {
                    return 'invalid';
                }

                $signature = (string) (explode('=', $pair, 2)[1] ?? '');

                continue;
            }

            if ($name === self::EXPIRES) {
                $expires = (string) (explode('=', $pair, 2)[1] ?? '');
            }

            $rest[] = $pair;
        }

        if ($signature === null || $signature === '') {
            return 'missing';
        }

        // Check against the current app key and the previous ones (key:rotate).
        $relative = self::relative(self::join($base, $rest));
        $matches  = false;

        foreach (self::verification_keys() as $key) {
            if (hash_equals(self::hash($relative, $key), $signature)) {
                $matches = true;

                break;
            }
        }

        if (!$matches) {
            return 'invalid';
        }

        if ($expires !== null) {
            if (!ctype_digit($expires) || (int) $expires <= ($now ?? time())) {
                return 'expired';
            }
        }

        return true;
    }

    /**
     * Tells whether the current request came from a valid signed URL.
     *
     * @param array<string, mixed>|null $server $_SERVER (default) or another array, in tests.
     */
    public static function valid_request(?array $server = null, ?int $now = null): bool
    {
        return self::check_request($server, $now) === true;
    }

    /**
     * Same as check(), for the current request (REQUEST_URI).
     *
     * @param array<string, mixed>|null $server
     */
    public static function check_request(?array $server = null, ?int $now = null): bool|string
    {
        $server ??= $_SERVER;

        return self::check((string) ($server['REQUEST_URI'] ?? '/'), $now);
    }

    /**
     * Returns the key used to sign: the current system.app_key.
     */
    private static function key(): string
    {
        return app_key::require_current('URL assinada');
    }

    /**
     * Returns the keys accepted when checking: the current one and the previous ones.
     *
     * @return list<string>
     */
    private static function verification_keys(): array
    {
        self::key();

        return app_key::all();
    }

    private static function hash(string $relative, ?string $key = null): string
    {
        return hash_hmac('sha256', 'url|' . $relative, $key ?? self::key());
    }

    /**
     * Turns the expiry into a unix timestamp; null when the link does not expire.
     */
    private static function expires_at(int|\DateTimeInterface|null $expires, int $now): ?int
    {
        if ($expires === null) {
            return null;
        }

        if ($expires instanceof \DateTimeInterface) {
            return $expires->getTimestamp();
        }

        if ($expires < 1) {
            throw new \InvalidArgumentException('O prazo da URL assinada precisa ser de pelo menos 1 minuto.');
        }

        return $now + $expires * 60;
    }

    /**
     * Splits the URL into the address (without the query and #fragment) and the 'name=value'
     * pairs of the query, unchanged.
     *
     * @return array{0: string, 1: list<string>}
     */
    private static function split(string $url): array
    {
        $url = explode('#', $url, 2)[0];

        [$base, $query] = array_pad(explode('?', $url, 2), 2, '');

        $pairs = array_values(array_filter(explode('&', $query), static fn (string $pair): bool => $pair !== ''));

        return [$base, $pairs];
    }

    /**
     * Removes the parameters with these names.
     *
     * @param list<string> $pairs
     * @param list<string> $names
     * @return list<string>
     */
    private static function without(array $pairs, array $names): array
    {
        return array_values(array_filter(
            $pairs,
            static fn (string $pair): bool => !in_array(rawurldecode(explode('=', $pair, 2)[0]), $names, true)
        ));
    }

    /**
     * Puts the URL back together.
     *
     * @param list<string> $pairs
     */
    private static function join(string $base, array $pairs): string
    {
        return $pairs === [] ? $base : $base . '?' . implode('&', $pairs);
    }

    /**
     * Returns only the path and query: 'https://empresa.com.br/a/b?x=1' → '/a/b?x=1'.
     */
    private static function relative(string $url): string
    {
        if (preg_match('~^[a-z][a-z0-9+.-]*://[^/?]*~i', $url, $match)) {
            $url = substr($url, strlen($match[0]));
        }

        if ($url === '' || $url[0] === '?') {
            $url = '/' . $url;
        }

        return $url;
    }
}
