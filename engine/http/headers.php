<?php

namespace MUCRM\engine\http;

/**
 * Cabeçalhos, status e cookies da resposta, num lugar só.
 *
 * Numa requisição de verdade, cada método chama a função do PHP (header(), setcookie(),
 * headers_list()...). No teste de feature (testing\test_case), o kernel roda dentro do
 * PHPUnit: aí os cabeçalhos ficam guardados aqui para o teste conferir, porque no CLI o
 * PHP descarta header() e já considera os cabeçalhos enviados.
 *
 *   headers::set('Content-Type: application/json');
 *   headers::set('Location: /clientes', true, 302);
 *   headers::cookie('lembrar', 'sim', ['path' => '/']);
 */
final class headers
{
    /** Guardando em memória (teste) em vez de enviar. */
    private static bool $capturing = false;

    /** @var list<string> Linhas "Nome: valor", na ordem. */
    private static array $lines = [];

    private static int $status = 200;

    /** @var array<string, array{value: string, options: array<string, mixed>}> */
    private static array $cookies = [];

    /** Passa a guardar em memória, começando do zero (uma requisição de teste). */
    public static function capture(): void
    {
        self::$capturing = true;
        self::$lines     = [];
        self::$status    = 200;
        self::$cookies   = [];
    }

    /** Volta a enviar pelo PHP. */
    public static function release(): void
    {
        self::$capturing = false;
        self::$lines     = [];
        self::$status    = 200;
        self::$cookies   = [];
    }

    public static function capturing(): bool
    {
        return self::$capturing;
    }

    /**
     * Mesmo contrato do header() do PHP: "HTTP/1.1 404 Not Found" define o status;
     * $replace = false acrescenta outra linha com o mesmo nome; $code > 0 define o status.
     */
    public static function set(string $line, bool $replace = true, int $code = 0): void
    {
        if (!self::$capturing) {
            header($line, $replace, $code);

            return;
        }

        if (preg_match('~^HTTP/\S+\s+(\d{3})~i', $line, $match)) {
            self::$status = (int) $match[1];

            return;
        }

        $name = trim(explode(':', $line, 2)[0]);

        if ($replace) {
            self::forget($name);
        }

        self::$lines[] = $name . ': ' . ltrim((string) (explode(':', $line, 2)[1] ?? ''));

        if ($code > 0) {
            self::$status = $code;
        } elseif (strcasecmp($name, 'Location') === 0 && self::$status !== 201 && (self::$status < 300 || self::$status >= 400)) {
            // Como o PHP: Location vira 302, a não ser que já haja um 201 ou um 3xx.
            self::$status = 302;
        }
    }

    /** header_remove(): sem nome, tira todos. */
    public static function remove(?string $name = null): void
    {
        if (!self::$capturing) {
            $name === null ? header_remove() : header_remove($name);

            return;
        }

        if ($name === null) {
            self::$lines   = [];
            self::$cookies = [];

            return;
        }

        self::forget($name);

        if (strcasecmp($name, 'Set-Cookie') === 0) {
            self::$cookies = [];
        }
    }

    /** @return list<string> headers_list() */
    public static function all(): array
    {
        if (!self::$capturing) {
            return headers_list();
        }

        $lines = self::$lines;

        foreach (self::$cookies as $name => $cookie) {
            $lines[] = 'Set-Cookie: ' . $name . '=' . rawurlencode($cookie['value']);
        }

        return $lines;
    }

    /** Valor do cabeçalho (o último com o nome), ou null. */
    public static function get(string $name): ?string
    {
        $found = null;

        foreach (self::all() as $line) {
            [$lineName, $value] = array_pad(explode(':', $line, 2), 2, '');

            if (strcasecmp(trim($lineName), $name) === 0) {
                $found = trim($value);
            }
        }

        return $found;
    }

    /** http_response_code(): só lê. */
    public static function status_code(): int
    {
        if (!self::$capturing) {
            $code = http_response_code();

            return is_int($code) ? $code : 200;
        }

        return self::$status;
    }

    /** http_response_code($code). */
    public static function status(int $code): void
    {
        if (!self::$capturing) {
            http_response_code($code);

            return;
        }

        self::$status = $code;
    }

    /** headers_sent(): guardando em memória, nunca. */
    public static function sent(): bool
    {
        return !self::$capturing && headers_sent();
    }

    /**
     * setcookie() com o array de opções (expires, path, domain, secure, httponly, samesite).
     *
     * @param array<string, mixed> $options
     */
    public static function cookie(string $name, string $value, array $options = []): void
    {
        if (!self::$capturing) {
            setcookie($name, $value, $options);

            return;
        }

        self::$cookies[$name] = ['value' => $value, 'options' => $options];
    }

    /**
     * Cookies gravados nesta resposta (só no teste).
     *
     * @return array<string, array{value: string, options: array<string, mixed>}>
     */
    public static function cookies(): array
    {
        return self::$cookies;
    }

    private static function forget(string $name): void
    {
        self::$lines = array_values(array_filter(
            self::$lines,
            static fn (string $line): bool => strcasecmp(trim(explode(':', $line, 2)[0]), $name) !== 0
        ));
    }
}
