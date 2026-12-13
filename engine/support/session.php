<?php

namespace MUCRM\engine\support;

/**
 * Gerencia o estado da sessão do usuário e a segurança contra CSRF.
 * Fornece uma interface limpa para manipulação da superglobal $_SESSION.
 */
class session
{
    private static bool $xsrf_shared = false;

    /** Motivo de a sessão ter sido encerrada nesta requisição ('idle' ou 'absolute'), ou null. */
    private static ?string $expired = null;

    /**
     * Inicia a sessão definindo flags de segurança e gera o token CSRF.
     *
     * Com system.session.idle_minutes (tempo parado) ou absolute_minutes (duração
     * máxima desde o login), a sessão que passou do tempo é zerada aqui: o usuário sai
     * de todos os guards e session::expired() diz o motivo.
     */
    public static function start(): void
    {
        if (\MUCRM\engine\core\kernel::running_in_process()) {
            // Teste de feature: a sessão é o array $_SESSION, guardado pelo test_case
            // entre uma requisição e outra (no CLI não há cookie nem arquivo de sessão).
            if (!isset($_SESSION) || !is_array($_SESSION)) {
                $_SESSION = [];
            }

            self::enforce_lifetime();
        } elseif (session_status() === PHP_SESSION_NONE) {
            // Antes do driver: o Redis lê o TTL do gc_maxlifetime ao ser criado.
            self::configure_lifetime();
            self::configure_driver();

            // Configurações de segurança do cookie de sessão
            session_start([
                'cookie_httponly'  => true,
                'cookie_secure'    => \MUCRM\engine\http\trusted_proxy::is_secure(),
                'cookie_samesite'  => 'Lax',
                'use_only_cookies' => true,
                'use_strict_mode'  => true,
            ]);

            self::enforce_lifetime();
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
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }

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
        $cli = PHP_SAPI === 'cli' && !\MUCRM\engine\core\kernel::running_in_process();

        if (self::$xsrf_shared || $cli || \MUCRM\engine\http\headers::sent()) {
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

        \MUCRM\engine\http\headers::cookie('XSRF-TOKEN', self::token(), [
            'expires'  => 0,
            'path'     => $path,
            'secure'   => \MUCRM\engine\http\trusted_proxy::is_secure(),
            'httponly' => false,
            'samesite' => 'Lax',
        ]);
    }

    /**
     * Tempos da sessão em minutos: [parada, máxima]. 0 = sem limite.
     *
     * @return array{0: int, 1: int}
     */
    public static function limits(): array
    {
        if (!function_exists('config')) {
            return [0, 0];
        }

        return [
            max(0, (int) (config('system.session.idle_minutes') ?: 0)),
            max(0, (int) (config('system.session.absolute_minutes') ?: 0)),
        ];
    }

    /**
     * A sessão passou do tempo? 'idle' (parada há mais de $idle minutos), 'absolute'
     * (aberta há mais de $absolute minutos) ou null. Sessão sem marcas (nova) não vence.
     *
     * @param array<string, mixed> $session
     */
    public static function lifetime_exceeded(array $session, int $now, int $idle, int $absolute): ?string
    {
        $started = isset($session['__started_at']) ? (int) $session['__started_at'] : null;
        $last    = isset($session['__last_activity']) ? (int) $session['__last_activity'] : null;

        if ($absolute > 0 && $started !== null && $now - $started > $absolute * 60) {
            return 'absolute';
        }

        if ($idle > 0 && $last !== null && $now - $last > $idle * 60) {
            return 'idle';
        }

        return null;
    }

    /**
     * Confere os tempos da sessão aberta e marca a atividade. Vencida: zera os dados,
     * troca o id e devolve o motivo. Chamado pelo start(); público para os testes.
     */
    public static function enforce_lifetime(?int $now = null): ?string
    {
        $now              = $now ?? time();
        [$idle, $absolute] = self::limits();

        if (!isset($_SESSION) || !is_array($_SESSION)) {
            $_SESSION = [];
        }

        $reason = self::lifetime_exceeded($_SESSION, $now, $idle, $absolute);

        if ($reason !== null) {
            $_SESSION = [];

            if (session_status() === PHP_SESSION_ACTIVE && !\MUCRM\engine\http\headers::sent()) {
                session_regenerate_id(true);
            }

            self::$expired = $reason;
        }

        $_SESSION['__started_at'] ??= $now;
        $_SESSION['__last_activity'] = $now;

        return $reason;
    }

    /**
     * A sessão desta requisição foi encerrada por tempo? 'idle', 'absolute' ou null.
     * Útil para avisar: "Sua sessão expirou por inatividade. Entre de novo."
     */
    public static function expired(): ?string
    {
        return self::$expired;
    }

    /** Testes: esquece o motivo de expiração da requisição anterior. */
    public static function reset_expired(): void
    {
        self::$expired = null;
    }

    /**
     * Testes de feature: esquece o que é de uma requisição só (o cookie XSRF-TOKEN já
     * enviado e o motivo de expiração). Os dados de $_SESSION continuam.
     */
    public static function forget_request_state(): void
    {
        self::$expired     = null;
        self::$xsrf_shared = false;
    }

    /**
     * Com tempos configurados, o PHP (e o TTL do Redis) guarda a sessão pelo menos esse
     * tempo; sem isso o coletor de lixo apagaria antes (padrão do PHP: 24 minutos).
     */
    private static function configure_lifetime(): void
    {
        [$idle, $absolute] = self::limits();
        $needed            = max($idle, $absolute) * 60;

        if ($needed > (int) ini_get('session.gc_maxlifetime')) {
            ini_set('session.gc_maxlifetime', (string) $needed);
        }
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
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }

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
