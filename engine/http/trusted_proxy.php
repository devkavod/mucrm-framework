<?php

namespace MUCRM\engine\http;

/**
 * Proxy confiável: IP real do cliente, HTTPS e host atrás de balanceador, Cloudflare
 * ou ingress.
 *
 * Os cabeçalhos X-Forwarded-* só valem quando a conexão vem de um proxy listado em
 * system.trusted_proxies. Sem a lista, o motor usa só o que o próprio servidor viu
 * (REMOTE_ADDR, HTTPS, HTTP_HOST) e ignora os cabeçalhos, que qualquer cliente pode
 * mandar.
 *
 *   // config/system.php
 *   'trusted_proxies' => ['10.0.0.0/8', '192.168.1.10'],
 *   'trusted_proxies' => 'private',             // redes internas (Docker, VPC, localhost)
 *   'trusted_proxies' => 'cloudflare',          // faixas publicadas pela Cloudflare
 *   'trusted_proxies' => ['cloudflare', '10.0.0.5'],
 *   'trusted_proxies' => '*',                   // qualquer origem (só se o servidor não
 *                                               // aceita conexão direta de fora)
 *   'trusted_proxies' => '10.0.0.0/8,cloudflare' // texto separado por vírgula (vem do .env)
 *
 *   trusted_proxy::client_ip();   // '200.150.10.20' em vez do IP do balanceador
 *   trusted_proxy::is_secure();   // true com TLS terminando no balanceador
 *   trusted_proxy::host();        // 'loja.com.br' vindo do X-Forwarded-Host
 */
final class trusted_proxy
{
    /** Redes internas: loopback, privadas (RFC 1918), link-local e IPv6 locais. */
    private const PRIVATE_RANGES = [
        '127.0.0.0/8', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '169.254.0.0/16',
        '::1/128', 'fc00::/7', 'fe80::/10',
    ];

    /**
     * Faixas da Cloudflare (https://www.cloudflare.com/ips/). Mudam raramente; se a
     * Cloudflare publicar uma faixa nova, ela entra numa versão do motor.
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
     * IP real do cliente.
     *
     * Atrás de proxy confiável, lê o X-Forwarded-For da direita para a esquerda e
     * devolve o primeiro IP que não é proxy confiável (o da esquerda pode ter sido
     * escrito pelo próprio cliente, por isso não é lido primeiro).
     *
     * @param array<string, mixed>|null $server $_SERVER (padrão) ou outro, para testes.
     */
    public static function client_ip(?array $server = null): string
    {
        $server ??= $_SERVER;
        $remote = self::remote_addr($server);

        if (!self::from_trusted_proxy($server)) {
            return $remote;
        }

        $chain = self::header_list($server, 'HTTP_X_FORWARDED_FOR');

        // Da direita (proxy mais perto) para a esquerda (cliente).
        for ($i = count($chain) - 1; $i >= 0; $i--) {
            $ip = self::clean_ip($chain[$i]);

            if ($ip === null) {
                // Valor inválido no meio da cadeia: não dá para confiar no que vem antes.
                break;
            }

            if (!self::is_trusted($ip)) {
                return $ip;
            }

            $remote = $ip;
        }

        // Todos eram proxies confiáveis: o mais à esquerda válido é o melhor palpite.
        return $remote;
    }

    /**
     * A requisição chegou por HTTPS (direto no PHP ou no proxy confiável)?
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
     * Host pedido pelo cliente, com porta quando não é a padrão.
     *
     * Atrás de proxy confiável usa X-Forwarded-Host (e X-Forwarded-Port). Host com
     * caractere estranho é descartado e cai no HTTP_HOST.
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
     * A conexão TCP veio de um proxy da lista?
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
     * O IP está na lista de proxies confiáveis?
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

    /**
     * Lista de faixas configurada, com os atalhos expandidos.
     *
     * @return list<string> ['*'] quando qualquer origem é confiável.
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
     * IP dentro da faixa? Aceita IP exato ou CIDR, IPv4 e IPv6.
     */
    public static function ip_in_range(string $ip, string $range): bool
    {
        [$subnet, $bits] = str_contains($range, '/') ? explode('/', $range, 2) : [$range, null];

        $ipBin     = @inet_pton($ip);
        $subnetBin = @inet_pton($subnet);

        // Tipos diferentes (IPv4 x IPv6) ou valor inválido nunca casam.
        if ($ipBin === false || $subnetBin === false || strlen($ipBin) !== strlen($subnetBin)) {
            return false;
        }

        $maxBits = strlen($ipBin) * 8;
        $bits    = $bits === null ? $maxBits : (ctype_digit($bits) ? (int) $bits : -1);

        if ($bits < 0 || $bits > $maxBits) {
            return false;
        }

        // Compara byte a byte só os $bits iniciais.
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

    /** REMOTE_ADDR válido, ou 127.0.0.1 (CLI e testes). */
    private static function remote_addr(array $server): string
    {
        return self::clean_ip((string) ($server['REMOTE_ADDR'] ?? '')) ?? '127.0.0.1';
    }

    /**
     * Valores de um cabeçalho com lista separada por vírgula, sem espaços.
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
     * IP válido, sem porta e sem colchetes ('[::1]:443' → '::1', '1.2.3.4:80' → '1.2.3.4').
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
     * Host com porta opcional; recusa espaço, barra, @ e outros caracteres que não
     * cabem num nome de host.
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
