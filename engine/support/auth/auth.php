<?php

namespace MUCRM\engine\support\auth;

use MUCRM\engine\support\facades\cache;
use MUCRM\engine\support\hash;
use MUCRM\engine\support\session;
use MUCRM\modules\account\models\user;

/**
 * Gerencia a autenticação de usuários e administradores no framework MUCRM.
 * Utiliza o conceito de "Guards" para permitir múltiplas sessões simultâneas.
 *
 * Não pré-carrega relações: isso é do model (lazy) ou do código da app.
 */
class auth
{
    /**
     * Cache do usuário autenticado para evitar múltiplas instanciações na mesma requisição.
     *
     * @var user[]
     */
    protected static array $cachedUsers = [];

    /**
     * Inicializa a sessão com as mesmas flags de segurança de session::start().
     */
    public static function init()
    {
        session::start();
    }

    /**
     * Autentica um usuário na sessão.
     *
     * @param object $user Instância do model de Usuário.
     * @param string $guard Prefixo da sessão (ex: 'user', 'admin').
     */
    public static function login(object $user, string $guard = 'user')
    {
        self::init();

        // PEGA O VALOR: Se a PK for 'memb___id', ele pega 'login_usuário'
        $primaryKeyName = $user->get_primary_key();
        $_SESSION[$guard . '_id'] = $user->{$primaryKeyName};

        // Não persistir to_array() completo (hash/tokens podem vazar no storage de sessão)
        unset($_SESSION[$guard . '_attributes']);

        session::regenerate();

        self::$cachedUsers[$guard] = $user;
    }

    /**
     * Recupera a instância do usuário autenticado.
     *
     * @param string $guard O prefixo da sessão.
     *
     * @return user|null
     */
    public static function user(string $guard = 'user')
    {
        self::init();

        if (isset(self::$cachedUsers[$guard])) {
            return self::$cachedUsers[$guard];
        }

        if (!isset($_SESSION[$guard . '_id'])) {
            return null;
        }

        $user = user::find($_SESSION[$guard . '_id']);

        if (!$user) {
            unset($_SESSION[$guard . '_id'], $_SESSION[$guard . '_attributes']);

            return null;
        }

        self::$cachedUsers[$guard] = $user;

        return self::$cachedUsers[$guard];
    }

    /**
     * Autentica pelo e-mail e senha e inicia a sessão do guard.
     *
     *   auth::attempt(['email' => $email, 'password' => $password], remember: true);
     *   auth::attempt($credentials, 'admin');   // 2º argumento string = guard
     *
     * @param array{email: string, password: string} $credentials
     * @param bool|string|null $remember Marca o login como "lembrar" (guardado em cache por 30
 *                                   dias), ou o nome do guard.
     * @param string           $guard    Guard (prefixo da sessão).
     * @return bool false se o usuário não existir ou a senha não conferir.
     */
    public static function attempt(array $credentials, bool|string|null $remember = null, string $guard = 'user'): bool
    {
        if (!isset($credentials['email'], $credentials['password'])) {
            return false;
        }

        $user = user::query()->where('email', trim($credentials['email']))->first();

        

        if (!$user || !hash::check((string) $credentials['password'], (string) $user->password)) {
            return false;
        }

        // Se o segundo argumento for uma string, ele representa o guard.
        if (is_string($remember)) {
            $guard = $remember;
            $remember = false;
        }

        $remember ??= false;

        self::login($user, $guard);

        cache::put($guard . '_remember', $remember, 60 * 24 * 30); // 30 dias

        return true;
    }

    /**
     * Verifica se existe um usuário autenticado no guarda específico.
     *
     * @param string $guard O prefixo da sessão.
     *
     * @return bool
     */
    public static function check(string $guard = 'user'): bool
    {
        return self::user($guard) !== null;
    }

    /**
     * Remove o usuário da sessão (Logout Parcial).
     *
     * @param string $guard O prefixo da sessão.
     */
    public static function logout(string $guard = 'user')
    {
        self::init();

        unset($_SESSION[$guard . '_id']);
        unset($_SESSION[$guard . '_attributes']);

        session::regenerate();

        unset(self::$cachedUsers[$guard]);
    }
}
