<?php

namespace MUCRM\engine\auth;

use MUCRM\engine\support\request;

/**
 * Verifica se a requisição está liberada pela allowlist da API
 * (IP, domínio, Origin URL ou comodín `*`).
 */
class api_allowlist
{
    /**
     * Indica se a requisição atende a alguma regra da lista.
     *
     * @param request            $request Requisição atual.
     * @param array<int, string> $allowed Regras (IPs, CIDR, origens, domínios ou '*').
     */
    public function allows(request $request, array $allowed): bool
    {
        $rules = array_values(array_filter(array_map(
            static fn ($r) => is_string($r) ? trim($r) : '',
            $allowed
        )));

        if ($rules === []) {
            return false;
        }

        if (in_array('*', $rules, true)) {
            return true;
        }

        $ip     = $request->ip();
        $hosts  = $this->request_hosts($request);
        $origin = $this->normalize_origin((string) ($request->header('Origin') ?? ''));

        foreach ($rules as $rule) {
            if ($rule === '*') {
                return true;
            }

            // IP literal
            if (filter_var($rule, FILTER_VALIDATE_IP)) {
                if (strcasecmp($ip, $rule) === 0) {
                    return true;
                }

                continue;
            }

            // CIDR (ex: 192.168.0.0/24)
            if (str_contains($rule, '/') && $this->ip_in_cidr($ip, $rule)) {
                return true;
            }

            // Origin completa (https://app.exemplo.com)
            if (str_starts_with($rule, 'http://') || str_starts_with($rule, 'https://')) {
                $ruleOrigin = $this->normalize_origin($rule);

                if ($origin !== '' && strcasecmp($origin, $ruleOrigin) === 0) {
                    return true;
                }

                $ruleHost = parse_url($rule, PHP_URL_HOST);

                if (is_string($ruleHost) && $ruleHost !== '' && $this->hosts_match($hosts, $ruleHost)) {
                    return true;
                }

                continue;
            }

            // Domínio / wildcard (exemplo.com, *.exemplo.com)
            if ($this->hosts_match($hosts, $rule)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Hosts derivados de Origin e Referer.
     *
     * @return list<string>
     */
    protected function request_hosts(request $request): array
    {
        $hosts = [];

        foreach (['Origin', 'Referer'] as $header) {
            $value = (string) ($request->header($header) ?? '');

            if ($value === '') {
                continue;
            }

            $host = parse_url($value, PHP_URL_HOST);

            if (is_string($host) && $host !== '') {
                $hosts[] = strtolower($host);
            }
        }

        return array_values(array_unique($hosts));
    }

    protected function normalize_origin(string $origin): string
    {
        return rtrim(trim($origin), '/');
    }

    /**
     * Indica se algum dos hosts casa com o padrão ('*', '*.exemplo.com' ou host exato).
     *
     * @param list<string> $hosts   Hosts de Origin e Referer.
     * @param string       $pattern Padrão configurado.
     */
    protected function hosts_match(array $hosts, string $pattern): bool
    {
        $pattern = strtolower(trim($pattern));

        if ($pattern === '' || $hosts === []) {
            return false;
        }

        foreach ($hosts as $host) {
            if ($this->host_matches_pattern($host, $pattern)) {
                return true;
            }
        }

        return false;
    }

    protected function host_matches_pattern(string $host, string $pattern): bool
    {
        if ($pattern === '*') {
            return true;
        }

        // *.exemplo.com
        if (str_starts_with($pattern, '*.')) {
            $suffix = substr($pattern, 1); // .exemplo.com

            return str_ends_with($host, $suffix) || $host === substr($pattern, 2);
        }

        return $host === $pattern;
    }

    protected function ip_in_cidr(string $ip, string $cidr): bool
    {
        $parts = explode('/', $cidr, 2);

        if (count($parts) !== 2) {
            return false;
        }

        [$subnet, $mask] = $parts;
        $mask            = (int) $mask;

        if (!filter_var($ip, FILTER_VALIDATE_IP) || !filter_var($subnet, FILTER_VALIDATE_IP)) {
            return false;
        }

        $ipBin     = @inet_pton($ip);
        $subnetBin = @inet_pton($subnet);

        if ($ipBin === false || $subnetBin === false || strlen($ipBin) !== strlen($subnetBin)) {
            return false;
        }

        $maxBits = strlen($ipBin) * 8;

        if ($mask < 0 || $mask > $maxBits) {
            return false;
        }

        $bytes     = intdiv($mask, 8);
        $remaining = $mask % 8;

        if ($bytes > 0 && substr($ipBin, 0, $bytes) !== substr($subnetBin, 0, $bytes)) {
            return false;
        }

        if ($remaining === 0) {
            return true;
        }

        $maskByte = (0xFF << (8 - $remaining)) & 0xFF;

        return (ord($ipBin[$bytes]) & $maskByte) === (ord($subnetBin[$bytes]) & $maskByte);
    }
}
