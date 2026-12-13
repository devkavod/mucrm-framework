<?php

namespace MUCRM\engine\support\auth;

use MUCRM\engine\auth\oidc_identity;
use MUCRM\engine\auth\two_factor;
use MUCRM\engine\support\facades\cache;
use MUCRM\engine\support\hash;
use MUCRM\engine\support\session;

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
     * @var object[]
     */
    protected static array $cachedUsers = [];

    /** Chave da sessão com os guards logados. */
    private const GUARDS = '__auth_guards';

    /**
     * Model dos usuários do login: app/shared/models/user.php. Outro model, só se o
     * app pedir: 'model' => \MUCRM\shared\models\admin::class em config/auth.php.
     *
     * @return class-string
     */
    public static function model(): string
    {
        return (string) (config('auth.model') ?: \MUCRM\shared\models\user::class);
    }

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

        // PEGA O VALOR: Se a PK for 'username', ele pega 'maria.silva'
        $primaryKeyName = $user->get_primary_key();
        $_SESSION[$guard . '_id'] = $user->{$primaryKeyName};

        // Não persistir to_array() completo (hash/tokens podem vazar no storage de sessão)
        unset($_SESSION[$guard . '_attributes']);

        // Marca da senha: se ela mudar em outro lugar, esta sessão cai (ver user()).
        $_SESSION[$guard . '_password'] = self::password_fingerprint($user);

        $guards = is_array($_SESSION[self::GUARDS] ?? null) ? $_SESSION[self::GUARDS] : [];
        $_SESSION[self::GUARDS] = array_values(array_unique([...$guards, $guard]));

        session::regenerate();

        self::$cachedUsers[$guard] = $user;
    }

    /**
     * Guards com login nesta sessão (ex.: ['user', 'admin']). O Inertia usa esta lista
     * para enviar page.props.auth sem o app configurar nada.
     *
     * @return list<string>
     */
    public static function guards(): array
    {
        $guards = is_array($_SESSION[self::GUARDS] ?? null) ? $_SESSION[self::GUARDS] : [];

        // Sessões abertas antes desta lista existir.
        if (isset($_SESSION['user_id'])) {
            $guards[] = 'user';
        }

        return array_values(array_filter(
            array_unique(array_map('strval', $guards)),
            static fn (string $guard) => isset($_SESSION[$guard . '_id'])
        ));
    }

    /**
     * Recupera a instância do usuário autenticado.
     *
     * @param string $guard O prefixo da sessão.
     *
     * @return \MUCRM\shared\models\user|null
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

        $user = self::model()::find($_SESSION[$guard . '_id']);

        if (!$user) {
            unset($_SESSION[$guard . '_id'], $_SESSION[$guard . '_attributes'], $_SESSION[$guard . '_password']);

            return null;
        }

        // A senha mudou depois deste login (recuperação de senha, troca em outro aparelho,
        // "sair dos outros dispositivos"): esta sessão não vale mais.
        $fingerprint = self::password_fingerprint($user);
        $stored      = $_SESSION[$guard . '_password'] ?? null;

        if (is_string($stored) && !hash_equals($stored, $fingerprint)) {
            self::forget_guard($guard);

            return null;
        }

        // Sessão aberta antes desta marca existir: passa a ter.
        if ($stored === null) {
            $_SESSION[$guard . '_password'] = $fingerprint;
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

        $user = self::model()::query()->where('email', trim($credentials['email']))->first();

        if (!$user || !hash::check((string) $credentials['password'], (string) $user->password)) {
            return false;
        }

        // Algoritmo ou custo do hash mudou desde que a senha foi gravada: regrava agora,
        // que temos a senha em texto. Falha aqui não impede o login.
        if (hash::needs_rehash((string) $user->password)) {
            try {
                self::force_fill($user, ['password' => hash::make((string) $credentials['password'])]);
                $user->save();
            } catch (\Throwable $e) {
                \MUCRM\engine\support\log::warning('Não foi possível regravar o hash da senha no login: ' . $e->getMessage());
            }
        }

        // Se o segundo argumento for uma string, ele representa o guard.
        if (is_string($remember)) {
            $guard = $remember;
            $remember = false;
        }

        $remember ??= false;

        // Senha ok, mas 2FA ligado: challenge, sem sessão ainda.
        if (two_factor::enabled($user)) {
            two_factor::challenge($user, $guard);
            cache::put($guard . '_remember', $remember, 60 * 24 * 30);

            return false;
        }

        self::login($user, $guard);

        cache::put($guard . '_remember', $remember, 60 * 24 * 30); // 30 dias

        return true;
    }

    /**
     * Cria sessão a partir de uma identidade OIDC.
     * Por padrão resolve o usuário pelo e-mail do id_token.
     *
     * @param callable(oidc_identity): (?object)|null $resolve
     */
    public static function login_from_oidc(
        oidc_identity $identity,
        ?callable $resolve = null,
        string $guard = 'user'
    ): bool {
        $user = $resolve !== null
            ? $resolve($identity)
            : self::resolve_oidc_user($identity);

        if ($user === null || !is_object($user)) {
            return false;
        }

        if (two_factor::enabled($user)) {
            two_factor::challenge($user, $guard);

            return false;
        }

        self::login($user, $guard);

        return true;
    }

    private static function resolve_oidc_user(oidc_identity $identity): ?object
    {
        if ($identity->email === null || $identity->email === '') {
            return null;
        }

        return self::model()::query()->where('email', trim($identity->email))->first();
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

        self::forget_guard($guard);

        session::regenerate();
    }

    /**
     * "Sair dos outros dispositivos": confere a senha atual e regrava o hash dela (sal
     * novo). As outras sessões do usuário caem no próximo acesso, em qualquer driver de
     * sessão; esta continua.
     *
     * @return bool false sem login ou com a senha errada.
     */
    public static function logout_other_devices(string $password, string $guard = 'user'): bool
    {
        $user = self::user($guard);

        if ($user === null || !hash::check($password, (string) $user->password)) {
            return false;
        }

        self::update_password($user, $password, $guard);

        return true;
    }

    /**
     * Troca a senha do usuário (já em texto; o hash é feito aqui) mantendo esta sessão.
     * As outras sessões dele caem no próximo acesso.
     *
     *   auth::update_password(auth('user'), $data['new_password']);
     */
    public static function update_password(object $user, string $password, string $guard = 'user'): void
    {
        self::force_fill($user, ['password' => hash::make($password)]);
        $user->save();

        $key = $user->get_primary_key();

        if (isset($_SESSION[$guard . '_id']) && (string) $_SESSION[$guard . '_id'] === (string) $user->{$key}) {
            $_SESSION[$guard . '_password'] = self::password_fingerprint($user);
            self::$cachedUsers[$guard]      = $user;
        }
    }

    /**
     * Marca da senha guardada na sessão: SHA-256 do hash gravado (nunca o hash em si).
     * Usuário sem coluna password (login só por OIDC): marca vazia, nada a conferir.
     */
    public static function password_fingerprint(object $user): string
    {
        $hash = (string) ($user->password ?? '');

        return $hash === '' ? '' : hash('sha256', 'mucrm-session|' . $hash);
    }

    /**
     * Grava atributos do usuário mesmo fora do $fillable do model (senha, data de
     * confirmação do e-mail): quem chama é o framework, não um formulário.
     *
     * @param array<string, mixed> $attributes
     */
    public static function force_fill(object $user, array $attributes): void
    {
        if (method_exists($user, 'force_fill')) {
            $user->force_fill($attributes);

            return;
        }

        foreach ($attributes as $key => $value) {
            $user->{$key} = $value;
        }
    }

    /** Testes e workers: esquece os usuários guardados nesta requisição. */
    public static function flush_cache(): void
    {
        self::$cachedUsers = [];
    }

    /** Tira o guard da sessão, sem trocar o id da sessão. */
    private static function forget_guard(string $guard): void
    {
        unset($_SESSION[$guard . '_id'], $_SESSION[$guard . '_attributes'], $_SESSION[$guard . '_password']);

        if (is_array($_SESSION[self::GUARDS] ?? null)) {
            $_SESSION[self::GUARDS] = array_values(array_diff($_SESSION[self::GUARDS], [$guard]));
        }

        unset(self::$cachedUsers[$guard]);
    }
}
