<?php

namespace MUCRM\engine\http;

/**
 * Checks that a URL typed by a customer (a webhook, an image to import) points to the public
 * internet, and not to this server or to its internal network.
 *
 *   http::with_headers($headers)->public_only()->post($customer->webhook_url);
 *
 * The name is turned into IPs here, and the connection uses these same IPs. Looking the name up
 * again later could be a trap: a public IP during the check and 127.0.0.1 in the connection.
 */
final class public_address
{
    /** Internal ranges that PHP's own filter does not know about. */
    private const INTERNAL_RANGES = [
        '100.64.0.0/10',   // carrier network (also used by cloud providers)
        '192.0.0.0/24',
        '192.0.2.0/24',
        '192.88.99.0/24',
        '198.18.0.0/15',
        '198.51.100.0/24',
        '203.0.113.0/24',
        '224.0.0.0/4',     // multicast
        '64:ff9b::/96',    // IPv4 inside IPv6
        '64:ff9b:1::/48',
        '2002::/16',
        '2001::/32',
        'fec0::/10',
        'ff00::/8',
    ];

    /**
     * Host, port and public addresses of the URL.
     *
     * @param callable(string): list<string>|null $resolver Finds the addresses of a name (tests).
     * @return array{host: string, port: int, addresses: list<string>}
     * @throws \InvalidArgumentException When the URL is not allowed.
     */
    public static function resolve(string $url, ?callable $resolver = null): array
    {
        // PHP and cURL read these characters in different ways: the host checked could not be the one called.
        if (preg_match('/[\s\\\\\x00-\x1f\x7f]/', $url) === 1) {
            throw new \InvalidArgumentException('URL inválida.');
        }

        $parts  = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host   = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));

        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw new \InvalidArgumentException('A URL precisa começar com http:// ou https://.');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new \InvalidArgumentException('A URL não pode levar usuário e senha.');
        }

        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $addresses = [$host];
        } elseif (self::is_domain($host)) {
            $addresses = $resolver !== null ? $resolver($host) : self::lookup($host);
        } else {
            // "2130706433" and "0x7f.1" are other ways to write 127.0.0.1.
            throw new \InvalidArgumentException("Endereço não aceito na URL: {$host}.");
        }

        if ($addresses === []) {
            throw new \InvalidArgumentException("O endereço {$host} não foi encontrado.");
        }

        foreach ($addresses as $address) {
            if (!self::is_public($address)) {
                throw new \InvalidArgumentException("A URL aponta para uma rede interna: {$host}.");
            }
        }

        return ['host' => $host, 'port' => $port, 'addresses' => $addresses];
    }

    /** Whether the IP belongs to the public internet. */
    public static function is_public(string $ip): bool
    {
        $packed = @inet_pton($ip);

        if ($packed === false) {
            return false;
        }

        // ::ffff:127.0.0.1 and ::127.0.0.1 carry an IPv4: check that one.
        if (strlen($packed) === 16 && (str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff") || str_starts_with($packed, str_repeat("\0", 12)))) {
            return self::is_public((string) inet_ntop(substr($packed, 12)));
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        foreach (self::INTERNAL_RANGES as $range) {
            if (self::in_range($packed, $range)) {
                return false;
            }
        }

        return true;
    }

    private static function in_range(string $packed, string $range): bool
    {
        [$network, $bits] = explode('/', $range);

        $network = (string) inet_pton($network);

        if (strlen($network) !== strlen($packed)) {
            return false;
        }

        $bytes = intdiv((int) $bits, 8);
        $rest  = (int) $bits % 8;

        if (substr($packed, 0, $bytes) !== substr($network, 0, $bytes)) {
            return false;
        }

        if ($rest === 0) {
            return true;
        }

        $mask = 0xff << (8 - $rest) & 0xff;

        return (ord($packed[$bytes]) & $mask) === (ord($network[$bytes]) & $mask);
    }

    /** A name whose last part starts with a letter, so it can never be read as a number. */
    private static function is_domain(string $host): bool
    {
        return strlen($host) <= 253
            && preg_match('/^(?:[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9_])?\.)*[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $host) === 1;
    }

    /** @return list<string> */
    private static function lookup(string $host): array
    {
        $addresses = gethostbynamel($host) ?: [];

        if ($addresses !== []) {
            return $addresses;
        }

        $records = @dns_get_record($host, DNS_AAAA) ?: [];

        return array_values(array_filter(array_column($records, 'ipv6')));
    }
}
