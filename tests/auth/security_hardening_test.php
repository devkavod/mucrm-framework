<?php

namespace MUCRM\Tests\auth;

use MUCRM\engine\auth\jwt;
use MUCRM\engine\auth\oidc_identity;
use MUCRM\engine\auth\oidc_provider;
use MUCRM\engine\auth\totp;
use MUCRM\engine\auth\two_factor;
use MUCRM\engine\cache\cache_manager;
use MUCRM\engine\core\config;
use MUCRM\engine\eloquent\builder;
use MUCRM\engine\eloquent\container;
use MUCRM\engine\eloquent\model;
use MUCRM\engine\http\http;
use MUCRM\engine\http\trusted_proxy;
use MUCRM\engine\support\auth\auth;
use MUCRM\engine\support\clock;
use MUCRM\engine\support\log;
use MUCRM\engine\support\request;
use MUCRM\engine\support\session;
use MUCRM\engine\support\url_manager;
use MUCRM\engine\support\validator;
use MUCRM\engine\testing\http_fake;
use MUCRM\Tests\support\fake_pdo;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Falhas encontradas na auditoria de segurança da 3.49.1. Cada teste repete o ataque.
 */
class security_hardening_test extends TestCase
{
    private fake_pdo $pdo;
    private mixed $dbBefore;
    private mixed $modelBefore;

    protected function setUp(): void
    {
        $this->dbBefore    = container::get('db');
        $this->modelBefore = config('auth.model');

        $this->pdo = new fake_pdo('mysql');
        $this->pdo->exec('CREATE TABLE sh_users (id INTEGER PRIMARY KEY, name TEXT, email TEXT, is_admin INTEGER DEFAULT 0, two_factor_secret TEXT, two_factor_confirmed_at TEXT)');
        container::set('db', $this->pdo);

        config::set('auth.model', sh_user::class);
        config::set('system.url', 'https://loja.com.br');
        url_manager::reset_cache();
        cache_manager::use_array_stores(true);

        session::start();
        $_SESSION = [];
        auth::flush_cache();
    }

    protected function tearDown(): void
    {
        clock::unfreeze();
        http_fake::clear();
        cache_manager::use_array_stores(false);
        container::set('db', $this->dbBefore);
        config::set('auth.model', $this->modelBefore);
        config::set('system.url', null);
        config::set('system.trusted_proxies', null);
        url_manager::reset_cache();
        auth::flush_cache();
        model::flush_model_cache();
        $_SESSION = [];
    }

    // ─── Atribuição em massa ────────────────────────────────────────────────

    /** @return array<string, array{0: string}> */
    public static function disguised_columns(): array
    {
        return ['símbolo' => ['is_admin!'], 'maiúsculas' => ['IS_ADMIN'], 'espaço' => [' is_admin'], 'tabela' => ['sh_users.is_admin'], 'quebra de linha' => ["is_admin\n"]];
    }

    #[DataProvider('disguised_columns')]
    public function test_guarded_column_cannot_be_reached_with_another_spelling(string $key): void
    {
        $user = new sh_user(['name' => 'Ana', $key => 1]);

        $this->assertSame(['name' => 'Ana'], $user->get_attributes());
    }

    // ─── OIDC ───────────────────────────────────────────────────────────────

    public function test_id_token_signed_with_the_public_key_is_refused(): void
    {
        $private = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA] + self::openssl_config());
        $this->assertNotFalse($private);
        $details = openssl_pkey_get_details($private);
        $b64     = static fn (string $bytes): string => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');

        $jwks = ['keys' => [['kty' => 'RSA', 'kid' => 'k1', 'n' => $b64($details['rsa']['n']), 'e' => $b64($details['rsa']['e'])]]];
        http_fake::fake(static fn () => http_fake::response($jwks));

        $provider = new oidc_provider('https://idp', 'client-1', 's', 'https://loja.com.br/cb', 'https://idp/a', 'https://idp/t', 'https://idp/jwks');
        $claims   = ['iss' => 'https://idp', 'aud' => 'client-1', 'sub' => '1', 'email' => 'dono@loja.com.br', 'exp' => time() + 60];

        openssl_pkey_export($private, $pem, null, self::openssl_config());
        $this->assertSame('1', $provider->identity_from_id_token(jwt::encode($claims, $pem, 'RS256', ['kid' => 'k1']))->subject);

        // O atacante só tem a chave pública e a usa como segredo do HS256.
        $forged = jwt::encode($claims, $details['key'], 'HS256', ['kid' => 'k1']);

        try {
            $provider->identity_from_id_token($forged);
            $this->fail('id_token forjado foi aceito');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('RS256', $e->getMessage());
        }

        $this->expectException(\RuntimeException::class);
        jwt::decode($forged, $details['key'], 'HS256');
    }

    public function test_id_token_without_expiration_is_refused(): void
    {
        $provider = (new oidc_provider('https://idp', 'c', 's', 'r', 'a', 't'))->with_static_key('segredo');

        $this->expectExceptionMessage('validade');
        $provider->identity_from_id_token(jwt::encode(['iss' => 'https://idp', 'aud' => 'c', 'sub' => '1'], 'segredo'));
    }

    public function test_oidc_login_by_email_needs_a_confirmed_email(): void
    {
        $this->pdo->exec("INSERT INTO sh_users (id, name, email) VALUES (1, 'Dono', 'dono@loja.com.br')");

        foreach ([[], ['email_verified' => false], ['email_verified' => 'false']] as $claims) {
            $this->assertFalse(auth::login_from_oidc(new oidc_identity('x', 'dono@loja.com.br', $claims, 'https://idp')));
            $this->assertArrayNotHasKey('user_id', $_SESSION);
        }

        $this->assertTrue(auth::login_from_oidc(new oidc_identity('x', 'dono@loja.com.br', ['email_verified' => true], 'https://idp')));
    }

    // ─── Segundo fator ──────────────────────────────────────────────────────

    private function user_with_2fa(): string
    {
        $secret = totp::secret();
        $this->pdo->prepare("INSERT INTO sh_users (id, name, email, two_factor_secret, two_factor_confirmed_at) VALUES (7, 'Bia', 'b@b.com', ?, '2026-01-01')")->execute([$secret]);
        clock::freeze(1_800_000_000);

        return $secret;
    }

    public function test_2fa_code_works_only_once(): void
    {
        $code = totp::code($this->user_with_2fa(), clock::now());
        $user = sh_user::find(7);

        two_factor::challenge($user);
        $this->assertTrue(two_factor::confirm($code));

        auth::logout();
        two_factor::challenge($user);
        $this->assertFalse(two_factor::confirm($code), 'O mesmo código não entra duas vezes.');
    }

    public function test_2fa_stops_after_five_wrong_codes(): void
    {
        $secret = $this->user_with_2fa();
        $user   = sh_user::find(7);
        $right  = totp::code($secret, clock::now());
        $wrong  = $right === '000000' ? '111111' : '000000';

        two_factor::challenge($user);

        for ($i = 0; $i < two_factor::MAX_ATTEMPTS; $i++) {
            $this->assertFalse(two_factor::confirm($wrong));
            $this->assertNotNull(two_factor::pending());
        }

        $this->assertFalse(two_factor::confirm($right));
        $this->assertNull(two_factor::pending(), 'Volta para o login.');

        // Refazer o login com a senha não dá novas tentativas dentro da janela.
        two_factor::challenge($user);
        $this->assertFalse(two_factor::confirm($right));
    }

    public function test_2fa_challenge_expires(): void
    {
        $this->user_with_2fa();
        two_factor::challenge(sh_user::find(7));

        clock::travel(two_factor::CHALLENGE_SECONDS + 1);

        $this->assertNull(two_factor::pending());
    }

    // ─── Endereços ──────────────────────────────────────────────────────────

    /** @return array<string, array{0: string, 1: bool}> */
    public static function urls(): array
    {
        return [
            'caminho'              => ['/pedidos?x=1', true],
            'mesmo site'           => ['https://loja.com.br/pedidos', true],
            'barra invertida'      => ['/\\evil.com', false],
            'barra invertida 2'    => ['\\\\evil.com', false],
            'usuário no endereço'  => ['http://evil.com\\@loja.com.br', false],
            'usuário'              => ['https://loja.com.br@evil.com/', false],
            'tab no meio'          => ["/\t/evil.com", false],
            'sem protocolo'        => ['//evil.com', false],
            'javascript'           => ['javascript:alert(1)', false],
            'outro site'           => ['https://evil.com/', false],
            'vazio'                => ['', false],
        ];
    }

    #[DataProvider('urls')]
    public function test_only_same_site_urls_are_accepted_for_redirect(string $url, bool $accepted): void
    {
        $this->assertSame($accepted, url_manager::is_same_site($url));
        $this->assertSame($accepted, mucrm_is_safe_return_url($url));
    }

    public function test_api_path_ignores_letter_case(): void
    {
        foreach (['/api', '/API/orders', '/Api/orders'] as $path) {
            $this->assertTrue(url_manager::is_api_path($path), $path);
        }

        $this->assertFalse(url_manager::is_api_path('/apicultura'));
    }

    public function test_cloudflare_does_not_vouch_for_x_forwarded_host(): void
    {
        config::set('system.trusted_proxies', ['cloudflare', '10.0.0.5']);
        $server = ['HTTP_HOST' => 'loja.com.br', 'HTTP_X_FORWARDED_HOST' => 'evil.com'];

        $this->assertSame('loja.com.br', trusted_proxy::host($server + ['REMOTE_ADDR' => '173.245.48.10']));
        $this->assertSame('evil.com', trusted_proxy::host($server + ['REMOTE_ADDR' => '10.0.0.5']), 'O balanceador da empresa continua valendo.');
    }

    public function test_emailed_links_need_a_fixed_address_in_production(): void
    {
        $before = config('system.environment');

        try {
            config::set('system.environment', 'production');
            url_manager::require_fixed_url('O link', 'fpm-fcgi');

            config::set('system.url', '');
            url_manager::require_fixed_url('O link', 'cli');

            config::set('system.environment', 'local');
            url_manager::require_fixed_url('O link', 'fpm-fcgi');

            config::set('system.environment', 'production');
            $this->expectExceptionMessage('APP_URL');
            url_manager::require_fixed_url('O link', 'fpm-fcgi');
        } finally {
            config::set('system.environment', $before);
        }
    }

    // ─── SQL, logs, cliente HTTP, validação ─────────────────────────────────

    public function test_sort_column_from_the_url_cannot_call_a_function(): void
    {
        $query = new builder($this->pdo, 'sh_users');
        $this->assertStringContainsString('MAX(`id`)', $query->order_by('max(id)')->to_sql());

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('SLEEP');
        (new builder($this->pdo, 'sh_users'))->order_by('sleep(id)')->to_sql();
    }

    public function test_query_values_go_to_the_log_without_content(): void
    {
        $before = config('system.debug');

        try {
            config::set('system.debug', false);
            $this->assertSame(['string(14)', 'int', 'null'], log::bindings(['123.456.789-09', 7, null]));

            config::set('system.debug', true);
            $this->assertSame(['123.456.789-09'], log::bindings(['123.456.789-09']));
        } finally {
            config::set('system.debug', $before);
        }
    }

    public function test_http_client_only_speaks_http(): void
    {
        $this->expectException(\Exception::class);
        http::get('file:///' . str_replace('\\', '/', __FILE__));
    }

    public function test_url_rule_refuses_script_schemes(): void
    {
        $passes = static fn (string $url): bool => validator::make(['site' => $url], 'site', 'url');

        $this->assertTrue($passes('https://cliente.com.br/x'));
        $this->assertFalse($passes('javascript://x/%0aalert(document.domain)'));
        $this->assertFalse($passes('JavaScript://x/%0aalert(1)'));
    }

    public function test_missing_header_does_not_return_the_token(): void
    {
        $before = $_SERVER;

        try {
            $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] = 'Bearer segredo';
            $request = new request();

            $this->assertSame('padrão', $request->header('X-Qualquer', 'padrão'));
            $this->assertSame('Bearer segredo', $request->header('Authorization'));
        } finally {
            $_SERVER = $before;
        }
    }

    /** O openssl do XAMPP precisa do caminho do openssl.cnf para criar chaves. */
    private static function openssl_config(): array
    {
        $file = dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf';

        return is_file($file) ? ['config' => $file] : [];
    }
}

class sh_user extends model
{
    protected string $table = 'sh_users';
    protected array $guarded = ['id', 'is_admin'];
    protected bool $timestamps = false;
}
