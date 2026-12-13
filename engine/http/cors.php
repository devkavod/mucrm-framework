<?php

namespace MUCRM\engine\http;

use MUCRM\engine\support\url_manager;

/**
 * CORS: deixa um front noutro domínio (app Vue, aplicativo, portal de parceiro) chamar a API.
 *
 * Configurado em config/cors.php (php mucrm publish:cors). Sem o arquivo, ou com 'paths'
 * vazio, nada muda. O kernel atende antes do roteador:
 *
 *   - preflight (OPTIONS com Origin e Access-Control-Request-Method) nos caminhos de
 *     'paths' volta 204 com os cabeçalhos, sem chegar no handler nem nos middlewares;
 *   - nas demais requisições desses caminhos, os cabeçalhos entram na resposta.
 *
 * Origem fora da lista não recebe Access-Control-Allow-Origin (o navegador bloqueia).
 * Com 'supports_credentials' => true, a origem é ecoada: nunca '*'.
 *
 * O middleware 'cors' aplica a mesma política numa rota fora de 'paths'.
 */
final class cors
{
    /** Valores usados quando config/cors.php não define a chave. */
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
     * Configuração com os padrões aplicados; listas sempre como list<string>.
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
     * Decide a resposta CORS da requisição (sem enviar nada).
     *
     * @param array<string, mixed>      $server   $_SERVER (ou um falso nos testes).
     * @param array<string, mixed>|null $settings Configuração; null lê config/cors.php.
     * @param bool                      $anyPath  true ignora 'paths' (middleware cors na rota).
     * @return array{preflight: bool, status: int|null, headers: array<string, string>}|null
     *         null quando não é uma requisição CORS deste app (sem Origin ou fora de 'paths').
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

        // Vary: o cache (CDN, navegador) não pode servir a resposta de uma origem para outra.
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
     * Chamado pelo kernel antes do roteador. Envia os cabeçalhos e, num preflight,
     * o 204: devolve true para o kernel encerrar a requisição.
     */
    public static function intercept(?array $server = null): bool
    {
        $result = self::resolve($server ?? $_SERVER);

        return $result !== null && self::emit($result);
    }

    /**
     * Envia o resultado de resolve(). true quando foi um preflight (resposta encerrada).
     *
     * @param array{preflight: bool, status: int|null, headers: array<string, string>} $result
     */
    public static function emit(array $result): bool
    {
        if (!headers::sent()) {
            foreach ($result['headers'] as $name => $value) {
                // Vary soma ao que já existir; os demais substituem.
                headers::set($name . ': ' . $value, $name !== 'Vary');
            }

            if ($result['status'] !== null) {
                status::send($result['status']);
            }
        }

        return $result['preflight'];
    }

    /**
     * 'api/*' pega /api e tudo abaixo; '*' pega qualquer caminho; sem '*', só o exato.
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
     * Origem na lista: igual (sem diferença de maiúsculas e sem barra final), '*', ou um
     * curinga de subdomínio como 'https://*.empresa.com.br'.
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
                // O curinga cobre só a parte do host: 'https://*.empresa.com' não aceita 'https://empresa.com.evil.io'.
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
