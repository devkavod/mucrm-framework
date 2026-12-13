<?php

namespace MUCRM\Tests\auth;

use MUCRM\engine\auth\email_verification;
use MUCRM\engine\auth\password_policy;
use MUCRM\engine\auth\password_reset;
use MUCRM\engine\core\config;
use MUCRM\engine\eloquent\container;
use MUCRM\engine\eloquent\model;
use MUCRM\engine\http\middleware\middleware_registry;
use MUCRM\engine\http\middleware\verified;
use MUCRM\engine\router\router;
use MUCRM\engine\support\auth\auth;
use MUCRM\engine\support\hash;
use MUCRM\engine\support\session;
use MUCRM\engine\support\url_manager;
use MUCRM\engine\support\url_signer;
use MUCRM\engine\support\validator;
use MUCRM\engine\testing\http_fake;
use MUCRM\Tests\support\fake_pdo;
use PHPUnit\Framework\TestCase;

/**
 * Item 14: senha forte, link de "esqueci a senha" (uso único, prazo), confirmação de
 * e-mail, tempo de sessão e "trocar a senha derruba as outras sessões".
 *
 * Banco: SQLite em memória que se apresenta como MySQL. Duas sessões (dois aparelhos)
 * são simuladas trocando o $_SESSION.
 */
class password_session_test extends TestCase
{
    private fake_pdo $pdo;

    private mixed $previousDb;

    private mixed $previousRouter;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousDb     = container::get('db');
        $this->previousRouter = container::get('router');

        $this->pdo = new fake_pdo('mysql');
        $this->pdo->exec('CREATE TABLE users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT, email TEXT, password TEXT, email_verified_at TEXT NULL
        )');
        $this->pdo->exec('CREATE TABLE password_reset_tokens (email TEXT PRIMARY KEY, token TEXT, created_at TEXT NULL)');
        container::set('db', $this->pdo);

        config::set('auth.model', password_test_user::class);
        config::set('auth.passwords', null);
        config::set('auth.password', null);
        config::set('auth.password_pwned_endpoint', null);
        config::set('auth.verification', null);
        config::set('system.session.idle_minutes', null);
        config::set('system.session.absolute_minutes', null);
        config::set('system.app_key', 'chave-de-teste-senha-0123456789abcdef');
        config::set('system.url', 'https://portal.empresa.com.br');
        url_manager::reset_cache();

        session::start();
        $_SESSION = [];
        auth::flush_cache();
        // O find() guarda os models por 60 s: cada teste tem o próprio usuário id 1.
        model::flush_model_cache();
        session::reset_expired();
        validator::flush_errors();
    }

    protected function tearDown(): void
    {
        http_fake::clear();
        auth::flush_cache();
        model::flush_model_cache();
        $_SESSION = [];

        config::set('auth.model', null);
        config::set('auth.passwords', null);
        config::set('auth.password', null);
        config::set('auth.password_pwned_endpoint', null);
        config::set('auth.verification', null);
        config::set('system.session.idle_minutes', null);
        config::set('system.session.absolute_minutes', null);
        config::set('system.app_key', '');
        config::set('system.url', '');
        url_manager::reset_cache();
        session::reset_expired();

        container::set('db', $this->previousDb);
        container::set('router', $this->previousRouter);

        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // Regra password e política
    // ------------------------------------------------------------------

    public function test_default_policy_asks_for_eight_characters_letters_and_numbers(): void
    {
        $this->assertSame([], password_policy::failures('contrato2026', password_policy::current()));
        $this->assertSame(['min'], password_policy::failures('abc12', password_policy::current()));
        $this->assertSame(['letters'], password_policy::failures('12345678', password_policy::current()));
        $this->assertSame(['numbers'], password_policy::failures('somenteletras', password_policy::current()));
        $this->assertSame(['min', 'numbers'], password_policy::failures('abc', password_policy::current()));
    }

    public function test_policy_reads_config_and_rule_parameters(): void
    {
        config::set('auth.password', ['min' => 12, 'mixed_case' => true, 'symbols' => true]);

        $policy = password_policy::current();
        $this->assertSame(12, $policy['min']);
        $this->assertTrue($policy['mixed_case']);
        $this->assertTrue($policy['symbols']);
        $this->assertFalse($policy['uncompromised']);

        $this->assertSame(['mixed_case', 'symbols'], password_policy::failures('financeiro2026', $policy));
        $this->assertSame([], password_policy::failures('Financeiro#2026', $policy));

        // Parâmetros da regra vão por cima do config: 'password:16,uncompromised'.
        $custom = password_policy::with_params(['16', 'uncompromised', 'mixed']);
        $this->assertSame(16, $custom['min']);
        $this->assertTrue($custom['uncompromised']);
        $this->assertTrue($custom['mixed_case']);
    }

    public function test_publish_auth_stub_has_the_same_defaults_as_the_code(): void
    {
        $stub = require dirname(__DIR__, 2) . '/stubs/config/auth.php';

        $this->assertSame(password_policy::DEFAULTS, $stub['password']);
        $this->assertSame('password_reset_tokens', $stub['passwords']['table']);
        $this->assertSame(password_reset::table(), $stub['passwords']['table']);
        $this->assertSame(password_reset::expire_minutes(), $stub['passwords']['expire']);
        $this->assertSame(password_reset::throttle_seconds(), $stub['passwords']['throttle']);
        $this->assertSame(60, $stub['verification']['expire']);
    }

    public function test_unknown_rule_parameter_is_an_error(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('parâmetro desconhecido [emoji]');

        password_policy::with_params(['emoji']);
    }

    public function test_unicode_letters_and_symbols_count(): void
    {
        $policy = password_policy::with_params(['mixed', 'symbols']);

        // Letras acentuadas são letras; maiúscula acentuada conta como maiúscula.
        $this->assertSame([], password_policy::failures('Ação-Fiscal9', $policy));
        // Espaço não é símbolo.
        $this->assertSame(['symbols'], password_policy::failures('Acao Fiscal 9', $policy));
        // Tamanho em caracteres, não em bytes: 'ççççççç1' tem 8 caracteres.
        $this->assertSame([], password_policy::failures('ççççççç1', password_policy::current()));
    }

    public function test_password_rule_lists_everything_missing_in_one_message(): void
    {
        config::set('auth.password', ['min' => 10, 'mixed_case' => true]);

        $result = validator::validate(['password' => 'abc'], ['password' => 'required|password']);

        $this->assertFalse($result->passes());
        $message = $result->errors()['password'];
        $this->assertStringContainsString('pelo menos 10 caracteres', $message);
        $this->assertStringContainsString('maiúsculas e minúsculas', $message);
        $this->assertStringContainsString('números', $message);
        // Com maiúscula e minúscula pedidas, "letras" sozinho não aparece repetido.
        $this->assertStringNotContainsString('caracteres, letras,', $message);

        $this->assertTrue(validator::validate(['password' => 'Contrato2026'], ['password' => 'required|password'])->passes());
    }

    public function test_password_rule_parameters_and_max(): void
    {
        $short = validator::validate(['password' => 'contrato2026'], ['password' => 'password:14']);
        $this->assertFalse($short->passes());
        $this->assertStringContainsString('pelo menos 14 caracteres', $short->errors()['password']);

        $long = validator::validate(['password' => str_repeat('a1', 200)], ['password' => 'password']);
        $this->assertFalse($long->passes());
        $this->assertStringContainsString('255', $long->errors()['password']);

        // Não-string (array no formulário) não passa.
        $this->assertFalse(validator::validate(['password' => ['x']], ['password' => 'password'])->passes());
    }

    public function test_password_rule_message_in_english(): void
    {
        $translator = \MUCRM\engine\support\translator::class;
        $previous   = config('system.locale');

        try {
            config::set('system.locale', 'en');
            $translator::boot_from_config();

            $result = validator::validate(['password' => 'abc'], ['password' => 'password']);
            $this->assertStringContainsString('at least 8 characters', $result->errors()['password']);
        } finally {
            config::set('system.locale', $previous);
            $translator::boot_from_config();
        }
    }

    public function test_leaked_password_check_sends_only_five_characters_of_the_hash(): void
    {
        $password = 'empresa123';
        $hash     = strtoupper(sha1($password));
        $prefix   = substr($hash, 0, 5);
        $suffix   = substr($hash, 5);

        http_fake::fake([
            '*' => ['body' => "0018A45C4D1DEF81644B54AB7F969B88D65:1\r\n{$suffix}:4231\r\nFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFF:0", 'status' => 200],
        ]);

        $this->assertSame(4231, password_policy::times_pwned($password));

        $sent = http_fake::recorded();
        $this->assertCount(1, $sent);
        $this->assertSame(password_policy::PWNED_ENDPOINT . $prefix, $sent[0]['url']);
        $this->assertStringNotContainsString($suffix, json_encode($sent));
        $this->assertStringNotContainsString($password, json_encode($sent));
        $this->assertSame('true', $sent[0]['headers']['Add-Padding'] ?? null);

        // Pela regra: recusada com a mensagem própria.
        $result = validator::validate(['password' => $password], ['password' => 'password:8,uncompromised']);
        $this->assertFalse($result->passes());
        $this->assertStringContainsString('vazamento', $result->errors()['password']);
    }

    public function test_password_not_in_leaks_passes_and_service_down_does_not_block(): void
    {
        http_fake::fake(['*' => ['body' => "0018A45C4D1DEF81644B54AB7F969B88D65:1", 'status' => 200]]);
        $this->assertSame(0, password_policy::times_pwned('Unica-Senha-2026'));
        $this->assertTrue(validator::validate(['password' => 'Unica-Senha-2026'], ['password' => 'password:8,uncompromised'])->passes());

        // Fora do ar: aceita (o cadastro não para por causa de um serviço de fora).
        http_fake::fake(['*' => ['body' => 'erro', 'status' => 503]]);
        $this->assertNull(password_policy::times_pwned('Unica-Senha-2026'));
        $this->assertTrue(validator::validate(['password' => 'Unica-Senha-2026'], ['password' => 'password:8,uncompromised'])->passes());
    }

    public function test_leak_check_endpoint_can_point_to_an_internal_mirror(): void
    {
        config::set('auth.password_pwned_endpoint', 'https://senhas.intranet.empresa.com.br/range');
        http_fake::fake(['*' => ['body' => '', 'status' => 200]]);

        password_policy::times_pwned('qualquer1');

        $this->assertStringStartsWith('https://senhas.intranet.empresa.com.br/range/', http_fake::recorded()[0]['url']);
    }

    // ------------------------------------------------------------------
    // Esqueci a senha
    // ------------------------------------------------------------------

    public function test_reset_link_works_once(): void
    {
        $user  = $this->user('ana.souza@empresa.com.br', 'Antiga2025');
        $token = $this->send_link('Ana.Souza@Empresa.com.br ');

        // Só o hash do token fica no banco.
        $row = $this->pdo->query('SELECT * FROM password_reset_tokens')->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('ana.souza@empresa.com.br', $row['email']);
        $this->assertSame(hash('sha256', $token), $row['token']);
        $this->assertSame(64, strlen($token));

        $this->assertTrue(password_reset::check('ana.souza@empresa.com.br', $token));
        $this->assertTrue(password_reset::reset('ana.souza@empresa.com.br', $token, 'Nova2026senha'));

        $fresh = password_test_user::find($user->id);
        $this->assertTrue(hash::check('Nova2026senha', $fresh->password));
        $this->assertFalse(hash::check('Antiga2025', $fresh->password));

        // Segunda vez com o mesmo link: não vale mais, e a senha não muda de novo.
        $this->assertSame('invalid', password_reset::reset('ana.souza@empresa.com.br', $token, 'Outra2026senha'));
        $this->assertTrue(hash::check('Nova2026senha', password_test_user::find($user->id)->password));
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM password_reset_tokens')->fetchColumn());
    }

    public function test_reset_link_expires(): void
    {
        config::set('auth.passwords', ['expire' => 30]);
        $this->user('caixa@empresa.com.br', 'Antiga2025');

        $start = 1_800_000_000;
        $token = $this->send_link('caixa@empresa.com.br', $start);

        $this->assertTrue(password_reset::check('caixa@empresa.com.br', $token, $start + 30 * 60));
        $this->assertSame('expired', password_reset::check('caixa@empresa.com.br', $token, $start + 30 * 60 + 1));

        // Vencido: recusa e apaga o token.
        $this->assertSame('expired', password_reset::reset('caixa@empresa.com.br', $token, 'Nova2026senha', $start + 3600));
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM password_reset_tokens')->fetchColumn());
        $this->assertSame('invalid', password_reset::reset('caixa@empresa.com.br', $token, 'Nova2026senha', $start + 60));
    }

    public function test_wrong_token_or_other_email_is_invalid(): void
    {
        $this->user('rh@empresa.com.br', 'Antiga2025');
        $this->user('ti@empresa.com.br', 'Antiga2025');
        $token = $this->send_link('rh@empresa.com.br');

        $this->assertSame('invalid', password_reset::check('rh@empresa.com.br', strrev($token)));
        $this->assertSame('invalid', password_reset::check('rh@empresa.com.br', ''));
        // O token de uma conta não serve para outra.
        $this->assertSame('invalid', password_reset::reset('ti@empresa.com.br', $token, 'Nova2026senha'));
        // E continua valendo para a dona.
        $this->assertTrue(password_reset::check('rh@empresa.com.br', $token));
    }

    public function test_new_link_replaces_the_previous_one(): void
    {
        config::set('auth.passwords', ['throttle' => 0]);
        $this->user('compras@empresa.com.br', 'Antiga2025');

        $first  = $this->send_link('compras@empresa.com.br');
        $second = $this->send_link('compras@empresa.com.br');

        $this->assertNotSame($first, $second);
        $this->assertSame('invalid', password_reset::check('compras@empresa.com.br', $first));
        $this->assertTrue(password_reset::check('compras@empresa.com.br', $second));
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM password_reset_tokens')->fetchColumn());
    }

    public function test_unknown_email_and_throttle_send_nothing(): void
    {
        $this->user('vendas@empresa.com.br', 'Antiga2025');
        $sent = [];
        $send = function (object $user, string $token) use (&$sent): void {
            $sent[] = $user->email;
        };

        $this->assertSame('unknown', password_reset::send_link('ninguem@empresa.com.br', $send));
        $this->assertSame('unknown', password_reset::send_link('   ', $send));

        $now = 1_800_000_000;
        $this->assertSame('sent', password_reset::send_link('vendas@empresa.com.br', $send, $now));
        // Pedir de novo dentro de 60 segundos: nada sai.
        $this->assertSame('throttled', password_reset::send_link('vendas@empresa.com.br', $send, $now + 59));
        $this->assertSame('sent', password_reset::send_link('vendas@empresa.com.br', $send, $now + 61));

        $this->assertSame(['vendas@empresa.com.br', 'vendas@empresa.com.br'], $sent);
    }

    public function test_prune_removes_only_expired_tokens(): void
    {
        config::set('auth.passwords', ['expire' => 60]);
        $this->user('a@empresa.com.br', 'Antiga2025');
        $this->user('b@empresa.com.br', 'Antiga2025');

        $now = 1_800_000_000;
        password_reset::create_token(password_test_user::query()->where('email', 'a@empresa.com.br')->first(), $now - 7200);
        password_reset::create_token(password_test_user::query()->where('email', 'b@empresa.com.br')->first(), $now - 600);

        $this->assertSame(1, password_reset::prune($now));
        $this->assertSame(['b@empresa.com.br'], $this->pdo->query('SELECT email FROM password_reset_tokens')->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function test_reset_for_deleted_account_is_invalid(): void
    {
        $user  = $this->user('saiu@empresa.com.br', 'Antiga2025');
        $token = $this->send_link('saiu@empresa.com.br');

        $this->pdo->exec('DELETE FROM users WHERE id = ' . (int) $user->id);
        model::flush_model_cache();

        $this->assertSame('invalid', password_reset::reset('saiu@empresa.com.br', $token, 'Nova2026senha'));
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM password_reset_tokens')->fetchColumn());
    }

    public function test_reset_table_name_is_configurable_and_checked(): void
    {
        $this->pdo->exec('CREATE TABLE portal_password_tokens (email TEXT PRIMARY KEY, token TEXT, created_at TEXT NULL)');
        config::set('auth.passwords', ['table' => 'portal_password_tokens']);
        $this->user('juridico@empresa.com.br', 'Antiga2025');

        $token = $this->send_link('juridico@empresa.com.br');
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM portal_password_tokens')->fetchColumn());
        $this->assertTrue(password_reset::reset('juridico@empresa.com.br', $token, 'Nova2026senha'));

        config::set('auth.passwords', ['table' => 'tokens; DROP TABLE users']);
        $this->expectException(\InvalidArgumentException::class);
        password_reset::delete('juridico@empresa.com.br');
    }

    // ------------------------------------------------------------------
    // Confirmação de e-mail
    // ------------------------------------------------------------------

    public function test_verification_link_is_signed_and_marks_the_column(): void
    {
        $this->routes();
        $user = $this->user('fiscal@empresa.com.br', 'Antiga2025');

        $url = email_verification::url($user);

        $this->assertStringStartsWith('https://portal.empresa.com.br/email/verificar/' . $user->id . '/' . sha1('fiscal@empresa.com.br') . '?expires=', $url);
        $this->assertTrue(url_signer::valid($url));
        // Trocar o id na URL quebra a assinatura.
        $this->assertFalse(url_signer::valid(str_replace('/verificar/' . $user->id . '/', '/verificar/999/', $url)));

        $this->assertFalse(email_verification::is_verified($user));
        $this->assertFalse(email_verification::verify($user, sha1('outro@empresa.com.br')));
        $this->assertTrue(email_verification::verify($user, sha1('fiscal@empresa.com.br')));

        $fresh = password_test_user::find($user->id);
        $this->assertTrue(email_verification::is_verified($fresh));
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) $fresh->email_verified_at);

        // De novo: continua true, sem regravar a data.
        $this->pdo->exec("UPDATE users SET email_verified_at = '2026-01-02 03:04:05' WHERE id = " . (int) $user->id);
        model::flush_model_cache();
        $again = password_test_user::find($user->id);
        $this->assertTrue(email_verification::verify($again, sha1('fiscal@empresa.com.br')));
        model::flush_model_cache();
        $this->assertSame('2026-01-02 03:04:05', (string) password_test_user::find($user->id)->email_verified_at);
    }

    public function test_verification_link_expires_and_follows_email_changes(): void
    {
        $this->routes();
        config::set('auth.verification', ['expire' => 15]);
        $user = $this->user('logistica@empresa.com.br', 'Antiga2025');

        $url     = email_verification::url($user);
        $expires = (int) (parse_url($url, PHP_URL_QUERY) ? explode('=', explode('&', parse_url($url, PHP_URL_QUERY))[0])[1] : 0);
        $this->assertEqualsWithDelta(time() + 15 * 60, $expires, 5);
        $this->assertSame('expired', url_signer::check($url, $expires + 1));

        // Trocou o e-mail da conta: o hash do link antigo não confere mais.
        $hash        = sha1('logistica@empresa.com.br');
        $user->email = 'logistica.nova@empresa.com.br';
        $this->assertFalse(email_verification::verify($user, $hash));
    }

    public function test_is_verified_treats_empty_and_zero_dates_as_not_verified(): void
    {
        $this->assertFalse(email_verification::is_verified(null));
        $this->assertFalse(email_verification::is_verified((object) ['email_verified_at' => null]));
        $this->assertFalse(email_verification::is_verified((object) ['email_verified_at' => '']));
        $this->assertFalse(email_verification::is_verified((object) ['email_verified_at' => '0000-00-00 00:00:00']));
        $this->assertTrue(email_verification::is_verified((object) ['email_verified_at' => '2026-03-01 10:00:00']));
    }

    public function test_verified_middleware(): void
    {
        $this->assertSame(verified::class, middleware_registry::resolve('verified'));
        $this->assertSame([verified::class, ['admin']], middleware_registry::parse('verified:admin'));

        // Sem login: deixa para o middleware de autenticação.
        $this->assertTrue((new verified())->handle());

        $user = $this->user('suporte@empresa.com.br', 'Antiga2025');
        auth::login($user, 'user');

        // Sem e-mail confirmado e sem a página "confirme seu e-mail": 403 em JSON.
        $previousUri            = $_SERVER['REQUEST_URI'] ?? null;
        $_SERVER['REQUEST_URI'] = '/api/pedidos';

        try {
            ob_start();
            $passed = (new verified())->handle();
            $out    = (string) ob_get_clean();

            $this->assertFalse($passed);
            $this->assertSame('{"message":"Confirme seu e-mail para continuar."}', $out);

            $this->pdo->exec("UPDATE users SET email_verified_at = '2026-03-01 10:00:00' WHERE id = " . (int) $user->id);
            auth::flush_cache();
            model::flush_model_cache();

            $this->assertTrue((new verified())->handle());
            // Outro guard sem login: passa (quem barra é o auth:admin).
            $this->assertTrue((new verified())->handle('admin'));
        } finally {
            $_SERVER['REQUEST_URI'] = $previousUri;
        }
    }

    // ------------------------------------------------------------------
    // Tempo de sessão
    // ------------------------------------------------------------------

    public function test_session_drops_after_idle_time(): void
    {
        config::set('system.session.idle_minutes', 30);
        $start = 1_800_000_000;

        $this->assertNull(session::enforce_lifetime($start));
        $_SESSION['user_id'] = 7;

        // 29 minutos depois: continua, e o relógio da inatividade recomeça.
        $this->assertNull(session::enforce_lifetime($start + 29 * 60));
        $this->assertSame(7, $_SESSION['user_id']);
        $this->assertNull(session::enforce_lifetime($start + 58 * 60));
        $this->assertSame(7, $_SESSION['user_id']);

        // Mais de 30 minutos parada: zera.
        $this->assertSame('idle', session::enforce_lifetime($start + 58 * 60 + 30 * 60 + 1));
        $this->assertArrayNotHasKey('user_id', $_SESSION);
        $this->assertSame('idle', session::expired());

        // A sessão nova começa a contar do zero.
        $this->assertSame($start + 88 * 60 + 1, $_SESSION['__started_at']);
    }

    public function test_session_drops_after_absolute_time_even_when_active(): void
    {
        config::set('system.session.idle_minutes', 30);
        config::set('system.session.absolute_minutes', 8 * 60);
        $start = 1_800_000_000;

        session::enforce_lifetime($start);
        $_SESSION['user_id'] = 7;

        // Ativa a cada 20 minutos por 8 horas: a inatividade nunca vence.
        for ($minute = 20; $minute <= 8 * 60; $minute += 20) {
            $this->assertNull(session::enforce_lifetime($start + $minute * 60), "minuto {$minute}");
        }

        $this->assertSame(7, $_SESSION['user_id']);
        $this->assertSame('absolute', session::enforce_lifetime($start + 8 * 60 * 60 + 60));
        $this->assertArrayNotHasKey('user_id', $_SESSION);
    }

    public function test_session_without_limits_never_expires(): void
    {
        $this->assertSame([0, 0], session::limits());

        session::enforce_lifetime(1_000);
        $_SESSION['user_id'] = 7;

        $this->assertNull(session::enforce_lifetime(1_000 + 365 * 86400));
        $this->assertSame(7, $_SESSION['user_id']);
        $this->assertNull(session::expired());
    }

    public function test_lifetime_exceeded_rules(): void
    {
        $this->assertNull(session::lifetime_exceeded([], 9_999_999, 1, 1));
        $this->assertSame('idle', session::lifetime_exceeded(['__last_activity' => 0, '__started_at' => 0], 61, 1, 0));
        $this->assertNull(session::lifetime_exceeded(['__last_activity' => 0, '__started_at' => 0], 60, 1, 0));
        // Os dois vencidos: o absoluto tem prioridade na mensagem.
        $this->assertSame('absolute', session::lifetime_exceeded(['__last_activity' => 0, '__started_at' => 0], 7200, 1, 60));
    }

    // ------------------------------------------------------------------
    // Trocar a senha derruba as outras sessões
    // ------------------------------------------------------------------

    public function test_reset_password_drops_the_session_on_the_other_device(): void
    {
        $user = $this->user('diretoria@empresa.com.br', 'Antiga2025');

        // Aparelho A: login.
        auth::login($user, 'user');
        $deviceA = $_SESSION;
        auth::flush_cache();

        // Aparelho B: pede o link e troca a senha (sem login).
        $_SESSION = [];
        $token    = $this->send_link('diretoria@empresa.com.br');
        $this->assertTrue(password_reset::reset('diretoria@empresa.com.br', $token, 'Nova2026senha'));

        // Aparelho A, próximo acesso: caiu.
        $_SESSION = $deviceA;
        auth::flush_cache();
        $this->assertNull(auth::user('user'));
        $this->assertFalse(auth::check('user'));
        $this->assertArrayNotHasKey('user_id', $_SESSION);
    }

    public function test_update_password_keeps_this_session_and_drops_the_others(): void
    {
        $user = $this->user('controladoria@empresa.com.br', 'Antiga2025');

        auth::login($user, 'user');
        $other = $_SESSION;
        auth::flush_cache();

        $_SESSION = [];
        auth::login(password_test_user::find($user->id), 'user');

        auth::update_password(auth::user('user'), 'Nova2026senha');
        auth::flush_cache();
        $this->assertSame((int) $user->id, (int) auth::user('user')->id, 'quem trocou continua logado');

        $mine     = $_SESSION;
        $_SESSION = $other;
        auth::flush_cache();
        $this->assertNull(auth::user('user'), 'o outro aparelho caiu');

        $_SESSION = $mine;
        auth::flush_cache();
        $this->assertTrue(auth::check('user'));
    }

    public function test_logout_other_devices_needs_the_current_password(): void
    {
        $user = $this->user('presidencia@empresa.com.br', 'Atual2026');

        auth::login($user, 'user');
        $other = $_SESSION;
        auth::flush_cache();

        $_SESSION = [];
        auth::login(password_test_user::find($user->id), 'user');
        $before = password_test_user::find($user->id)->password;

        $this->assertFalse(auth::logout_other_devices('errada'));
        $this->assertSame($before, password_test_user::find($user->id)->password);

        $this->assertTrue(auth::logout_other_devices('Atual2026'));
        $after = password_test_user::find($user->id)->password;
        $this->assertNotSame($before, $after, 'hash regravado com sal novo');
        $this->assertTrue(hash::check('Atual2026', $after), 'a senha é a mesma');

        auth::flush_cache();
        $this->assertTrue(auth::check('user'));

        $_SESSION = $other;
        auth::flush_cache();
        $this->assertFalse(auth::check('user'));

        // Sem login: false.
        $_SESSION = [];
        auth::flush_cache();
        $this->assertFalse(auth::logout_other_devices('Atual2026'));
    }

    public function test_session_from_before_the_fingerprint_keeps_working(): void
    {
        $user = $this->user('antigo@empresa.com.br', 'Antiga2025');

        // Sessão aberta por uma versão sem a marca: só o id.
        $_SESSION = ['user_id' => $user->id];

        $this->assertNotNull(auth::user('user'));
        $this->assertSame(auth::password_fingerprint($user), $_SESSION['user_password']);
        $this->assertStringNotContainsString($user->password, (string) $_SESSION['user_password']);
    }

    public function test_user_without_password_column_has_empty_fingerprint(): void
    {
        $this->assertSame('', auth::password_fingerprint((object) ['password' => null]));
        $this->assertSame('', auth::password_fingerprint((object) []));
        $this->assertSame(64, strlen(auth::password_fingerprint((object) ['password' => 'x'])));
    }

    public function test_login_rehashes_an_old_hash(): void
    {
        $old  = password_hash('Antiga2025', PASSWORD_BCRYPT, ['cost' => 4]);
        $user = $this->user('legado@empresa.com.br', 'Antiga2025', $old);
        $this->assertTrue(hash::needs_rehash($old));

        $this->assertTrue(auth::attempt(['email' => 'legado@empresa.com.br', 'password' => 'Antiga2025']));

        $stored = password_test_user::find($user->id)->password;
        $this->assertNotSame($old, $stored);
        $this->assertFalse(hash::needs_rehash($stored));
        $this->assertTrue(hash::check('Antiga2025', $stored));

        // A sessão do login já guarda a marca do hash novo: continua logada.
        auth::flush_cache();
        $this->assertTrue(auth::check('user'));

        // Hash atual: não regrava.
        auth::logout('user');
        $this->assertTrue(auth::attempt(['email' => 'legado@empresa.com.br', 'password' => 'Antiga2025']));
        $this->assertSame($stored, password_test_user::find($user->id)->password);
    }

    public function test_wrong_password_does_not_rehash(): void
    {
        $old  = password_hash('Antiga2025', PASSWORD_BCRYPT, ['cost' => 4]);
        $user = $this->user('erro@empresa.com.br', 'Antiga2025', $old);

        $this->assertFalse(auth::attempt(['email' => 'erro@empresa.com.br', 'password' => 'outra']));
        $this->assertSame($old, password_test_user::find($user->id)->password);
    }

    // ------------------------------------------------------------------

    private function user(string $email, string $password, ?string $hash = null): password_test_user
    {
        $this->pdo->prepare('INSERT INTO users (name, email, password) VALUES (?, ?, ?)')
            ->execute(['Colaborador', $email, $hash ?? hash::make($password)]);

        return password_test_user::find((int) $this->pdo->lastInsertId());
    }

    /** Pede o link e devolve o token que iria no e-mail. */
    private function send_link(string $email, ?int $now = null): string
    {
        $token  = null;
        $result = password_reset::send_link($email, function (object $user, string $plain) use (&$token): void {
            $token = $plain;
        }, $now);

        $this->assertSame('sent', $result);

        return (string) $token;
    }

    private function routes(): void
    {
        $router = new router('https://portal.empresa.com.br');
        $router->get('/email/verificar/{id:int}/{hash}', fn () => '')->name(email_verification::ROUTE);
        container::set('router', $router);
    }
}

class password_test_user extends model
{
    protected string $table = 'users';

    protected bool $timestamps = false;

    // Sem password e email_verified_at: o framework grava os dois mesmo fora do $fillable.
    protected $fillable = ['name', 'email'];

    protected $hidden = ['password'];
}
