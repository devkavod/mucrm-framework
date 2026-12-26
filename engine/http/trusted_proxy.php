<?php

namespace MUCRM\engine\http;

/**
 * Finds the visitor's real IP, HTTPS and host when the site is behind a proxy: a server that
 * receives the request first and passes it on (load balancer, Cloudflare, Docker or Kubernetes).
 *
 * The proxy sends the original data in X-Forwarded-* headers, but any visitor can also write
 * them. So they are used only when the connection comes from a proxy listed in
 * system.trusted_proxies. Without the list, only what the server itself saw is used
 * (REMOTE_ADDR, HTTPS, HTTP_HOST).
 *
 *   // config/system.php
 *   'trusted_proxies' => ['10.0.0.0/8', '192.168.1.10'],
 *   'trusted_proxies' => 'private',             // internal networks (Docker, VPC, localhost)
 *   'trusted_proxies' => 'cloudflare',          // ranges published by Cloudflare
 *   'trusted_proxies' => ['cloudflare', '10.0.0.5'],
 *   'trusted_proxies' => '*',                   // any origin (only if the server does not
 *                                               // accept a direct connection from outside)
 *   'trusted_proxies' => '10.0.0.0/8,cloudflare' // comma-separated text (comes from .env)
 *
 *   trusted_proxy::client_ip();   // '200.150.10.20' instead of the balancer's IP
 *   trusted_proxy::is_secure();   // true when the visitor uses HTTPS up to the balancer
 *   trusted_proxy::host();        // 'shop.example.com' from X-Forwarded-Host
 */
final class trusted_proxy
{
    /** Internal networks: this machine, private networks (RFC 1918), link-local, and local IPv6. */
    private const PRIVATE_RANGES = [
        '127.0.0.0/8', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '169.254.0.0/16',
        '::1/128', 'fc00::/7', 'fe80::/10',
    ];

    /**
     * IP ranges of Cloudflare (https://www.cloudflare.com/ips/). They rarely change; a new range
     * arrives with a framework update.
     */
    private const CLOUDFLARE_RANGES = [
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22',
        '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20',
        '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
        '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32',
        '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
    ];

    /**
     * The client's real IP.
     *
     * Behind a trusted proxy, reads X-Forwarded-For from right to left and returns
     * the first IP that is not a trusted proxy (the leftmost one may have been
     * written by the client, so it is not read first).
     *
     * @param array<string, mixed>|null $server $_SERVER (default) or another one, for tests.
     */
    public static function client_ip(?array $server = null): string
    {
        $server ??= $_SERVER;
        $remote = self::remote_addr($server);

        if (!self::from_trusted_proxy($server)) {
            return $remote;
        }

        $chain = self::header_list($server, 'HTTP_X_FORWARDED_FOR');

        // From the right (nearest proxy) to the left (the client).
        for ($i = count($chain) - 1; $i >= 0; $i--) {
            $ip = self::clean_ip($chain[$i]);

            if ($ip === null) {
                // An invalid value in the middle of the chain: what comes before it cannot be trusted.
                break;
            }

            if (!self::is_trusted($ip)) {
                return $ip;
            }

            $remote = $ip;
        }

        // They were all trusted proxies: the leftmost valid one is the best guess.
        return $remote;
    }

    /**
     * Did the request arrive over HTTPS (directly in PHP, or at a trusted proxy)?
     *
     * @param array<string, mixed>|null $server
     */
    public static function is_secure(?array $server = null): bool
    {
        $server ??= $_SERVER;
        $https  = strtolower((string) ($server['HTTPS'] ?? ''));

        if ($https !== '' && $https !== 'off') {
            return true;
        }

        if ((string) ($server['REQUEST_SCHEME'] ?? '') === 'https') {
            return true;
        }

        if (!self::from_trusted_proxy($server)) {
            return false;
        }

        $proto = self::header_list($server, 'HTTP_X_FORWARDED_PROTO')[0] ?? '';

        if ($proto !== '') {
            return strtolower($proto) === 'https';
        }

        return strtolower((string) ($server['HTTP_X_FORWARDED_SSL'] ?? '')) === 'on';
    }

    /**
     * Host the client asked for, with the port when it is not the default.
     *
     * Behind a trusted proxy, uses X-Forwarded-Host (and X-Forwarded-Port). A host
     * with a strange character is dropped and HTTP_HOST is used instead.
     *
     * @param array<string, mixed>|null $server
     */
    public static function host(?array $server = null): string
    {
        $server ??= $_SERVER;
        $host   = self::clean_host((string) ($server['HTTP_HOST'] ?? '')) ?? 'localhost';

        if (!self::from_trusted_proxy($server)) {
            return $host;
        }

        // Cloudflare keeps the real Host and passes along whatever X-Forwarded-Host the client typed.
        if (self::is_cloudflare((string) ($server['REMOTE_ADDR'] ?? ''))) {
            return $host;
        }

        $forwarded = self::clean_host(self::header_list($server, 'HTTP_X_FORWARDED_HOST')[0] ?? '');

        if ($forwarded === null) {
            return $host;
        }

        $port = self::header_list($server, 'HTTP_X_FORWARDED_PORT')[0] ?? '';

        if (!str_contains($forwarded, ':') && ctype_digit($port)) {
            $default = self::is_secure($server) ? '443' : '80';

            if ($port !== $default) {
                $forwarded .= ':' . $port;
            }
        }

        return $forwarded;
    }

    /**
     * Did the TCP connection come from a proxy on the list?
     *
     * @param array<string, mixed>|null $server
     */
    public static function from_trusted_proxy(?array $server = null): bool
    {
        $server ??= $_SERVER;
        $remote = self::clean_ip((string) ($server['REMOTE_ADDR'] ?? ''));

        return $remote !== null && self::is_trusted($remote);
    }

    /**
     * Is the IP on the trusted-proxy list?
     */
    public static function is_trusted(string $ip): bool
    {
        $ranges = self::ranges();

        if ($ranges === ['*']) {
            return true;
        }

        foreach ($ranges as $range) {
            if (self::ip_in_range($ip, $range)) {
                return true;
            }
        }

        return false;
    }

    private static function is_cloudflare(string $remote): bool
    {
        $ip = self::clean_ip($remote);

        foreach ($ip === null ? [] : self::CLOUDFLARE_RANGES as $range) {
            if (self::ip_in_range($ip, $range)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Configured range list, with the shortcuts expanded.
     *
     * @return list<string> ['*'] when any origin is trusted.
     */
    public static function ranges(): array
    {
        $config = config('system.trusted_proxies', []);

        if (is_string($config)) {
            $config = explode(',', $config);
        }

        if (!is_array($config)) {
            return [];
        }

        $ranges = [];

        foreach ($config as $item) {
            $item = strtolower(trim((string) $item));

            if ($item === '') {
                continue;
            }

            if ($item === '*') {
                return ['*'];
            }

            $expanded = match ($item) {
                'private'    => self::PRIVATE_RANGES,
                'cloudflare' => self::CLOUDFLARE_RANGES,
                default      => [$item],
            };

            array_push($ranges, ...$expanded);
        }

        return array_values(array_unique($ranges));
    }

    /**
     * Is the IP inside the range? Accepts an exact IP or CIDR, IPv4 and IPv6.
     */
    public static function ip_in_range(string $ip, string $range): bool
    {
        [$subnet, $bits] = str_contains($range, '/') ? explode('/', $range, 2) : [$range, null];

        $ipBin     = @inet_pton($ip);
        $subnetBin = @inet_pton($subnet);

        // Different types (IPv4 vs IPv6) or an invalid value never match.
        if ($ipBin === false || $subnetBin === false || strlen($ipBin) !== strlen($subnetBin)) {
            return false;
        }

        $maxBits = strlen($ipBin) * 8;
        $bits    = $bits === null ? $maxBits : (ctype_digit($bits) ? (int) $bits : -1);

        if ($bits < 0 || $bits > $maxBits) {
            return false;
        }

        // Compares only the first $bits, byte by byte.
        $fullBytes = intdiv($bits, 8);

        if (strncmp($ipBin, $subnetBin, $fullBytes) !== 0) {
            return false;
        }

        $rest = $bits % 8;

        if ($rest === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return (ord($ipBin[$fullBytes]) & $mask) === (ord($subnetBin[$fullBytes]) & $mask);
    }

    /** A valid REMOTE_ADDR, or 127.0.0.1 (CLI and tests). */
    private static function remote_addr(array $server): string
    {
        return self::clean_ip((string) ($server['REMOTE_ADDR'] ?? '')) ?? '127.0.0.1';
    }

    /**
     * Values of a comma-separated header, with the spaces trimmed.
     *
     * @return list<string>
     */
    private static function header_list(array $server, string $key): array
    {
        $value = $server[$key] ?? '';

        if (!is_string($value) || trim($value) === '') {
            return [];
        }

        return array_values(array_filter(array_map('trim', explode(',', $value)), static fn ($v) => $v !== ''));
    }

    /**
     * A valid IP, without the port and without brackets ('[::1]:443' → '::1', '1.2.3.4:80' → '1.2.3.4').
     */
    private static function clean_ip(string $value): ?string
    {
        $value = trim($value);

        if (preg_match('/^\[([^\]]+)\](?::\d+)?$/', $value, $m)) {
            $value = $m[1];
        } elseif (preg_match('/^(\d{1,3}(?:\.\d{1,3}){3}):\d+$/', $value, $m)) {
            $value = $m[1];
        }

        return filter_var($value, FILTER_VALIDATE_IP) !== false ? $value : null;
    }

    /**
     * Host with an optional port; rejects space, slash, @, and other characters that
     * do not belong in a host name.
     */
    private static function clean_host(string $value): ?string
    {
        $value = strtolower(trim($value));

        if ($value === '' || strlen($value) > 255) {
            return null;
        }

        $ok = preg_match('/^(?:[a-z0-9](?:[a-z0-9\-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9\-]{0,61}[a-z0-9])?)*|\[[0-9a-f:.]+\])(?::\d{1,5})?$/', $value);

        return $ok === 1 ? $value : null;
    }
}
