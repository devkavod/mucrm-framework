<?php

namespace MUCRM\engine\support;

/**
 * Gerencia o estado da sessão do usuário e a segurança contra CSRF.
 * Fornece uma interface limpa para manipulação da superglobal $_SESSION.
 */
class session
{
    private static bool $xsrf_shared = false;
    /**
     * Inicia a sessão definindo flags de segurança e gera o token CSRF.
     */
    public static function start(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            self::configure_driver();

            // Configurações de segurança do cookie de sessão
            session_start([
                'cookie_httponly'  => true,
                'cookie_secure'    => isset($_SERVER['HTTPS']),
                'cookie_samesite'  => 'Lax',
                'use_only_cookies' => true,
                'use_strict_mode'  => true,
            ]);
        }

        // Token único de CSRF para formulários (compatível com legado _csrf_token)
        if (!self::has('_token')) {
            $legacy = self::get('_csrf_token');

            self::set('_token', is_string($legacy) && $legacy !== ''
                ? $legacy
                : bin2hex(random_bytes(32)));
        }

        if (self::has('_csrf_token')) {
            self::forget('_csrf_token');
        }

        self::share_xsrf_cookie();
    }

    /**
     * Define um valor na sessão.
     *
     * @param string $key Chave identificadora.
     * @param mixed $value Valor a ser armazenado.
     */
    public static function set(string $key, mixed $value): void
    {
        $_SESSION[$key] = $value;
    }

    /**
     * Pega um valor da sessão
     */
    public static function get(string $key, mixed $default = null): mixed
    {
        return $_SESSION[$key] ?? $default;
    }

    /**
     * Verifica se existe uma chave
     */
    public static function has(string $key): bool
    {
        return isset($_SESSION[$key]);
    }

    /**
     * Remove um item da sessão
     */
    public static function forget(string $key): void
    {
        unset($_SESSION[$key]);
    }

    /**
     * Recupera o token CSRF atual.
     *
     * @return string
     */
    public static function token(): string
    {
        if (!self::has('_token')) {
            self::set('_token', bin2hex(random_bytes(32)));
        }

        return (string) self::get('_token', '');
    }

    /** Confere o token CSRF com o da sessão (comparação em tempo constante). */
    public static function validate_token(?string $token): bool
    {
        $token = trim((string) $token);

        if ($token === '') {
            return false;
        }

        return hash_equals(self::token(), $token);
    }

    /**
     * Regenera o ID da sessão e o token CSRF.
     * Essencial para prevenir ataques de Session Fixation após o login.
     */
    public static function regenerate(): void
    {
        session_regenerate_id(true);
        self::set('_token', bin2hex(random_bytes(32)));
        self::$xsrf_shared = false;
        self::share_xsrf_cookie();
    }

    /**
     * Cookie lido pelo JavaScript (Fetch/Alpine) e reenviado em X-XSRF-TOKEN.
     * Não é HttpOnly: o cliente precisa ler o valor.
     */
    private static function share_xsrf_cookie(): void
    {
        if (self::$xsrf_shared || PHP_SAPI === 'cli' || headers_sent()) {
            return;
        }

        self::$xsrf_shared = true;

        $path = '/';

        if (class_exists(url_manager::class)) {
            $basePath = parse_url(url_manager::get_base_url(), PHP_URL_PATH);

            if (is_string($basePath) && $basePath !== '' && $basePath !== '/') {
                $path = rtrim($basePath, '/') . '/';
            }
        }

        setcookie('XSRF-TOKEN', self::token(), [
            'expires'  => 0,
            'path'     => $path,
            'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
            'httponly' => false,
            'samesite' => 'Lax',
        ]);
    }

    /**
     * Driver de sessão: native (padrão) ou redis (system.session.driver).
     */
    private static function configure_driver(): void
    {
        $driver = 'native';

        if (function_exists('config')) {
            $configured = config('system.session.driver');

            if (is_string($configured) && $configured !== '') {
                $driver = strtolower($configured);
            }
        }

        if ($driver !== 'redis') {
            return;
        }

        $connection = 'default';

        if (function_exists('config')) {
            $name = config('system.session.redis');

            if (is_string($name) && $name !== '') {
                $connection = $name;
            } else {
                $name = config('system.session.connection');

                if (is_string($name) && $name !== '') {
                    $connection = $name;
                }
            }
        }

        session_set_save_handler(new redis_session_handler($connection), true);
    }

    /**
     * Destrói todos os dados da sessão e limpa a superglobal.
     */
    public static function destroy(): void
    {
        session_destroy();
        unset($_SESSION);
    }

    /**
     * Lê e remove um dado flash da sessão.
     *
     * @return mixed null se não existir.
     */
    public static function flash(string $key)
    {
        $data = $_SESSION['__flash__with__data'][$key] ?? null;

        if (isset($_SESSION['__flash__with__data'][$key])) {
            unset($_SESSION['__flash__with__data'][$key]);
        }

        return $data;
    }
}
