<?php

namespace MUCRM\Tests\auth;

use MUCRM\engine\auth\concerns\has_api_tokens;
use MUCRM\engine\auth\jwt;
use MUCRM\engine\auth\oidc_provider;
use MUCRM\engine\auth\password_reset;
use MUCRM\engine\auth\token_manager;
use MUCRM\engine\cache\array_cache;
use MUCRM\engine\cache\cache_manager;
use MUCRM\engine\cache\store;
use MUCRM\engine\core\config;
use MUCRM\engine\database\connection;
use MUCRM\engine\eloquent\container;
use MUCRM\engine\eloquent\model;
use MUCRM\engine\support\auth\auth;
use MUCRM\engine\support\clock;
use MUCRM\engine\support\hash;
use MUCRM\engine\support\rate_limiter;
use MUCRM\engine\support\session;
use MUCRM\engine\support\url_manager;
use MUCRM\engine\testing\http_fake;
use MUCRM\Tests\support\fake_pdo;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Riscos residuais do login: tempo de resposta, tentativas simultâneas, tokens depois da
 * troca de senha e o fluxo OIDC (state, nonce, PKCE).
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class login_protection_test extends TestCase
{
    private const KEY = 'chave-hmac-de-teste-oidc-0123456789';

    private fake_pdo $pdo;

    protected function setUp(): void
    {
        $this->pdo = new fake_pdo('mysql');
        $this->pdo->exec("ATTACH DATABASE ':memory:' AS information_schema");
        $this->pdo->exec('CREATE TABLE information_schema.tables (table_schema TEXT, table_name TEXT)');
        $this->pdo->exec('CREATE TABLE lp_users (id INTEGER PRIMARY KEY, email TEXT, password TEXT)');
        $this->pdo->exec('CREATE TABLE password_reset_tokens (email TEXT PRIMARY KEY, token TEXT, created_at TEXT)');
        container::set('db', connection::swap_for_test($this->pdo));

        // schema::has_table() do SQL Server: a única que não usa função do banco.
        config::set('system.database.default', 'sqlsrv');
        config::set('auth.model', lp_user::class);
        config::set('auth.revoke_tokens_on_password_change', null);
        config::set('system.app_key', 'chave-de-teste-login-0123456789abcdef');
        config::set('system.url', 'https://portal.empresa.com.br');
        url_manager::reset_cache();
        cache_manager::use_array_stores(true);

        session::start();
        $_SESSION = [];
        auth::flush_cache();
        model::flush_model_cache();
    }

    protected function tearDown(): void
    {
        clock::unfreeze();
        http_fake::clear();
        $_SESSION = [];
    }

    // ─── Tempo de resposta ──────────────────────────────────────────────────

    public function test_unknown_account_takes_as_long_as_a_wrong_password(): void
    {
        $this->create_user('ana@empresa.com.br', 'senha-certa-1');
        $this->pdo->exec("INSERT INTO lp_users (email, password) VALUES ('sem-senha@empresa.com.br', '')");

        $wrong   = $this->fastest(['email' => 'ana@empresa.com.br', 'password' => 'errada']);
        $unknown = $this->fastest(['email' => 'ninguem@empresa.com.br', 'password' => 'errada']);
        $empty   = $this->fastest(['email' => 'sem-senha@empresa.com.br', 'password' => 'errada']);

        // Antes, a conta que não existe respondia dezenas de vezes mais rápido.
        $this->assertGreaterThan($wrong * 0.5, $unknown);
        $this->assertGreaterThan($wrong * 0.5, $empty);
    }

    public function test_unknown_account_with_a_null_byte_is_just_a_failed_login(): void
    {
        $this->assertFalse(auth::attempt(['email' => 'ninguem@empresa.com.br', 'password' => "a\0b"]));
    }

    // ─── Tentativas simultâneas ─────────────────────────────────────────────

    public function test_simultaneous_attempts_do_not_pass_the_limit(): void
    {
        // Todas leem o contador antes de qualquer uma gravar: get() sempre vazio.
        $counter = 0;
        $store   = $this->createStub(store::class);
        $store->method('get')->willReturn(null);
        $store->method('increment_seconds')->willReturnCallback(static function () use (&$counter): int {
            return ++$counter;
        });

        $limiter = new rate_limiter($store);
        $passed  = 0;

        for ($i = 0; $i < 20; $i++) {
            $passed += $limiter->attempt('login:ana', 5, 60) ? 1 : 0;
        }

        $this->assertSame(5, $passed);
    }

    public function test_locked_key_is_not_extended_by_new_attempts(): void
    {
        $store   = new array_cache('bloqueio');
        $limiter = new rate_limiter($store);

        for ($i = 0; $i < 5; $i++) {
            $this->assertTrue($limiter->attempt('login:ana', 5, 60));
        }

        $this->assertFalse($limiter->attempt('login:ana', 5, 60));
        $this->assertSame(5, (int) $store->get('login:ana'));

        $limiter->clear('login:ana');
        $this->assertTrue($limiter->attempt('login:ana', 5, 60));
    }

    // ─── Tokens de API depois da troca de senha ─────────────────────────────

    public function test_password_change_deletes_the_other_tokens_of_that_user_only(): void
    {
        $this->create_tokens_table();
        $manager = new token_manager();
        $ana     = $this->create_user('ana@empresa.com.br', 'antiga-1');
        $bia     = $this->create_user('bia@empresa.com.br', 'antiga-1');

        $current = $manager->create($ana, 'celular');
        $stolen  = $manager->create($ana, 'copiado');
        $other   = $manager->create($bia, 'celular');

        $ana->with_access_token($manager->find_by_plain_text($current->plainTextToken));
        auth::update_password($ana, 'nova-senha-2');

        $this->assertNotNull($manager->find_by_plain_text($current->plainTextToken), 'o aparelho que trocou a senha continua');
        $this->assertNull($manager->find_by_plain_text($stolen->plainTextToken));
        $this->assertNotNull($manager->find_by_plain_text($other->plainTextToken), 'outro usuário não é afetado');
    }

    public function test_forgotten_password_deletes_every_token(): void
    {
        $this->create_tokens_table();
        $manager = new token_manager();
        $token   = $manager->create($user = $this->create_user('ana@empresa.com.br', 'antiga-1'), 'celular');

        $this->assertTrue(password_reset::reset('ana@empresa.com.br', password_reset::create_token($user), 'nova-senha-2'));
        $this->assertNull($manager->find_by_plain_text($token->plainTextToken));
    }

    public function test_tokens_stay_when_the_app_turns_the_policy_off(): void
    {
        config::set('auth.revoke_tokens_on_password_change', false);
        $this->create_tokens_table();
        $manager = new token_manager();
        $token   = $manager->create($user = $this->create_user('ana@empresa.com.br', 'antiga-1'), 'celular');

        auth::update_password($user, 'nova-senha-2');

        $this->assertNotNull($manager->find_by_plain_text($token->plainTextToken));
    }

    public function test_password_change_works_in_an_app_without_the_tokens_table(): void
    {
        $user = $this->create_user('ana@empresa.com.br', 'antiga-1');

        auth::update_password($user, 'nova-senha-2');

        $this->assertTrue(auth::attempt(['email' => 'ana@empresa.com.br', 'password' => 'nova-senha-2']));
    }

    // ─── OIDC ───────────────────────────────────────────────────────────────

    public function test_oidc_login_checks_state_nonce_and_pkce(): void
    {
        parse_str((string) parse_url($this->provider()->begin(), PHP_URL_QUERY), $sent);

        $this->assertSame('S256', $sent['code_challenge_method']);
        $this->fake_token_answer(['nonce' => $sent['nonce']]);

        $identity = $this->provider()->finish(['state' => $sent['state'], 'code' => 'c1']);
        $this->assertSame('sub-1', $identity->subject);

        // O provedor recebe o verificador que gera o desafio enviado no começo.
        $verifier = (string) (http_fake::recorded()[0]['data']['code_verifier'] ?? '');
        $this->assertSame($sent['code_challenge'], rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='));

        $this->assert_refused(['state' => $sent['state'], 'code' => 'c1'], 'state');
    }

    public function test_oidc_answer_not_started_here_is_refused(): void
    {
        $this->assert_refused(['state' => 'inventado', 'code' => 'c1'], 'state');
        $this->assert_refused(['code' => 'c1'], 'state');

        // Começou em outro provedor da mesma aplicação.
        parse_str((string) parse_url($this->provider('outro-cliente')->begin(), PHP_URL_QUERY), $sent);
        $this->assert_refused(['state' => $sent['state'], 'code' => 'c1'], 'state');
    }

    public function test_oidc_login_expires(): void
    {
        clock::freeze(time());
        parse_str((string) parse_url($this->provider()->begin(), PHP_URL_QUERY), $sent);
        clock::freeze(time() + 601);

        $this->assert_refused(['state' => $sent['state'], 'code' => 'c1'], 'state');
    }

    public function test_oidc_token_with_another_nonce_or_client_is_refused(): void
    {
        parse_str((string) parse_url($this->provider()->begin(), PHP_URL_QUERY), $sent);
        $this->fake_token_answer(['nonce' => 'de-outro-login']);
        $this->assert_refused(['state' => $sent['state'], 'code' => 'c1'], 'Nonce');

        parse_str((string) parse_url($this->provider()->begin(), PHP_URL_QUERY), $sent);
        $this->fake_token_answer(['nonce' => $sent['nonce'], 'aud' => ['cliente-1', 'cliente-2'], 'azp' => 'cliente-2']);
        $this->assert_refused(['state' => $sent['state'], 'code' => 'c1'], 'azp');

        parse_str((string) parse_url($this->provider()->begin(), PHP_URL_QUERY), $sent);
        $this->assert_refused(['state' => $sent['state'], 'code' => 'c1', 'iss' => 'https://falso.com'], 'iss');
    }

    private function provider(string $client = 'cliente-1'): oidc_provider
    {
        return (new oidc_provider(
            'https://conta.exemplo.com',
            $client,
            'segredo',
            'https://portal.empresa.com.br/login/retorno',
            'https://conta.exemplo.com/authorize',
            'https://conta.exemplo.com/token',
        ))->with_static_key(self::KEY);
    }

    /** @param array<string, mixed> $claims */
    private function fake_token_answer(array $claims): void
    {
        $token = jwt::encode($claims + [
            'iss' => 'https://conta.exemplo.com',
            'aud' => 'cliente-1',
            'sub' => 'sub-1',
            'exp' => time() + 600,
        ], self::KEY);

        http_fake::clear();
        http_fake::fake(['https://conta.exemplo.com/token' => ['body' => ['id_token' => $token], 'status' => 200]]);
    }

    /** @param array<string, mixed> $query */
    private function assert_refused(array $query, string $reason): void
    {
        try {
            $this->provider()->finish($query);
            $this->fail('O login deveria ter sido recusado.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString($reason, $e->getMessage());
        }
    }

    private function create_user(string $email, string $password): lp_user
    {
        $this->pdo->prepare('INSERT INTO lp_users (email, password) VALUES (?, ?)')->execute([$email, hash::make($password)]);

        return lp_user::where('email', $email)->first();
    }

    private function create_tokens_table(): void
    {
        $this->pdo->exec("INSERT INTO information_schema.tables VALUES ('dbo', 'api_tokens')");
        $this->pdo->exec('CREATE TABLE api_tokens (id INTEGER PRIMARY KEY, tokenable_type TEXT, tokenable_id TEXT, name TEXT, token TEXT, abilities TEXT, last_used_at TEXT, expires_at TEXT, created_at TEXT)');
    }

    /** @param array{email: string, password: string} $credentials */
    private function fastest(array $credentials): float
    {
        $times = [];

        for ($i = 0; $i < 3; $i++) {
            $start   = hrtime(true);
            $this->assertFalse(auth::attempt($credentials));
            $times[] = hrtime(true) - $start;
        }

        return (float) min($times);
    }
}

class lp_user extends model
{
    use has_api_tokens;

    protected string $table = 'lp_users';
    protected bool $timestamps = false;
}
