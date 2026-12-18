<?php

namespace MUCRM\Tests\auth;

use MUCRM\engine\auth\remember_login;
use MUCRM\engine\auth\totp;
use MUCRM\engine\auth\two_factor;
use MUCRM\engine\core\config;
use MUCRM\engine\core\kernel;
use MUCRM\engine\eloquent\container;
use MUCRM\engine\eloquent\model;
use MUCRM\engine\http\headers;
use MUCRM\engine\support\auth\auth;
use MUCRM\engine\support\hash;
use MUCRM\engine\support\session;
use MUCRM\engine\support\url_manager;
use MUCRM\Tests\support\fake_pdo;
use PHPUnit\Framework\TestCase;

/**
 * "Manter conectado": a sessão acaba e o cookie do aparelho refaz o login.
 *
 * Banco: SQLite em memória. O aparelho é o $_COOKIE; "a sessão venceu" é um $_SESSION vazio.
 */
class remember_login_test extends TestCase
{
    private const NOW = 1_800_000_000;

    private const COOKIE = 'mucrm_remember_user';

    private fake_pdo $pdo;

    private mixed $previousDb;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousDb = container::get('db');
        $this->pdo        = new fake_pdo('mysql');
        $this->pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT, password TEXT, two_factor_secret TEXT NULL, two_factor_confirmed_at TEXT NULL)');
        $this->create_table();
        container::set('db', $this->pdo);

        config::set('auth.model', remember_test_user::class);
        config::set('auth.remember', null);
        config::set('system.session.idle_minutes', null);
        config::set('system.session.absolute_minutes', null);
        config::set('system.url', 'https://portal.empresa.com.br');
        url_manager::reset_cache();

        $_COOKIE = [];
        kernel::in_process(true, ob_get_level());
        $this->session_over();
    }

    protected function tearDown(): void
    {
        kernel::in_process(false);
        headers::release();
        session::forget_request_state();
        auth::flush_cache();
        model::flush_model_cache();
        $_SESSION = [];
        $_COOKIE  = [];

        config::set('auth.model', null);
        config::set('auth.remember', null);
        config::set('system.session.absolute_minutes', null);
        config::set('system.url', '');
        url_manager::reset_cache();
        container::set('db', $this->previousDb);

        parent::tearDown();
    }

    public function test_session_over_signs_in_again_with_the_same_csrf_token(): void
    {
        $user = $this->user();
        $this->assertTrue(auth::attempt(['email' => $user->email, 'password' => 'Contrato2026'], true));

        $sent = headers::cookies()[self::COOKIE];
        $this->assertTrue($sent['options']['httponly']);
        $this->assertSame('Lax', $sent['options']['samesite']);
        $this->assertSame('/', $sent['options']['path']);
        $this->assertEqualsWithDelta(time() + 30 * 86400, $sent['options']['expires'], 5);

        $token = session::token();
        $this->assertSame($token, headers::cookies()['XSRF-TOKEN']['value']);

        $this->session_over();
        $this->assertFalse(auth::check());

        remember_login::resume();

        $this->assertSame((int) $user->id, (int) auth::user()->id);
        $this->assertSame(['user'], auth::guards());
        // A página que já estava aberta envia o formulário com este token.
        $this->assertTrue(session::validate_token($token));
        $this->assertSame($token, headers::cookies()['XSRF-TOKEN']['value']);
    }

    public function test_without_remember_there_is_no_cookie_and_no_query(): void
    {
        $user = $this->user();
        $this->pdo->reset_statements();

        $this->assertTrue(auth::attempt(['email' => $user->email, 'password' => 'Contrato2026']));
        auth::logout();
        remember_login::resume();

        $this->assertArrayNotHasKey(self::COOKIE, headers::cookies());
        $this->assertSame([], preg_grep('/remember_tokens/', $this->pdo->statements));
    }

    public function test_only_the_hash_of_the_secret_is_stored(): void
    {
        auth::login($this->user(), 'user', true);
        [$selector, $secret] = explode('.', $_COOKIE[self::COOKIE]);

        $row = $this->rows()[0];
        $this->assertSame($selector, $row['selector']);
        $this->assertSame(hash('sha256', $secret), $row['token']);
        $this->assertStringNotContainsString($secret, (string) json_encode($row));
    }

    public function test_logout_forgets_this_device_and_keeps_the_others(): void
    {
        $user = $this->user();
        auth::login($user, 'user', true);
        $tablet = $_COOKIE;

        $_COOKIE = [];
        $this->session_over();
        auth::login($user, 'user', true);
        $phone = $_COOKIE;
        $this->assertCount(2, $this->rows());

        auth::logout();
        $this->assertSame('', headers::cookies()[self::COOKIE]['value']);
        $this->assertSame(1, headers::cookies()[self::COOKIE]['options']['expires']);
        $this->assertCount(1, $this->rows());

        // Nem uma cópia antiga do cookie entra.
        $this->assertFalse($this->comes_back($phone));
        $this->assertTrue($this->comes_back($tablet));
    }

    public function test_login_without_remember_forgets_the_previous_cookie(): void
    {
        auth::login($this->user('ana@empresa.com.br'), 'user', true);
        auth::login($this->user('bia@empresa.com.br'), 'user');

        $this->assertSame([], $_COOKIE);
        $this->assertSame([], $this->rows());
    }

    public function test_password_change_drops_the_other_devices_and_keeps_this_one(): void
    {
        $user = $this->user();
        auth::login($user, 'user', true);
        $other = $_COOKIE;

        $_COOKIE = [];
        $this->session_over();
        auth::login(remember_test_user::find($user->id), 'user', true);
        $stolen = $_COOKIE;

        auth::update_password(auth::user(), 'Nova2026senha');
        $mine = $_COOKIE;

        $this->assertNotSame($stolen, $mine);
        $this->assertFalse($this->comes_back($other));
        $this->assertFalse($this->comes_back($stolen));
        $this->assertTrue($this->comes_back($mine));
    }

    public function test_turning_two_factor_on_asks_for_a_new_login(): void
    {
        $user = $this->user();
        auth::login($user, 'user', true);
        $cookies = $_COOKIE;
        $this->assertTrue($this->comes_back($cookies));

        $this->pdo->exec("UPDATE users SET two_factor_secret = 'JBSWY3DPEHPK3PXP', two_factor_confirmed_at = '2026-01-01 00:00:00'");
        $this->assertFalse($this->comes_back($cookies));
    }

    public function test_two_factor_remembers_only_after_the_code(): void
    {
        $secret = totp::secret();
        $user   = $this->user();
        $this->pdo->prepare("UPDATE users SET two_factor_secret = ?, two_factor_confirmed_at = '2026-01-01 00:00:00'")->execute([$secret]);
        model::flush_model_cache();

        $this->assertFalse(auth::attempt(['email' => $user->email, 'password' => 'Contrato2026'], true));
        $this->assertSame([], $this->rows());

        $this->assertTrue(two_factor::confirm(totp::code($secret)));
        $this->assertCount(1, $this->rows());
        $this->assertArrayNotHasKey('user', $_SESSION['__auth_2fa_remember'] ?? []);
        $this->assertTrue($this->comes_back($_COOKIE));
    }

    public function test_tampered_cookie_does_not_sign_in(): void
    {
        auth::login($this->user(), 'user', true);
        [$selector, $secret] = explode('.', $_COOKIE[self::COOKIE]);

        foreach (['', 'x', $selector, "{$selector}.{$secret}\n", strtoupper("{$selector}.{$secret}"), ['a']] as $value) {
            $this->assertFalse($this->comes_back([self::COOKIE => $value]), (string) json_encode($value));
        }

        // O cookie de um guard não serve para outro.
        $this->assertFalse($this->comes_back(['mucrm_remember_admin' => "{$selector}.{$secret}"]));
        $this->assertFalse(auth::check('admin'));
    }

    public function test_wrong_secret_does_not_sign_in_and_clears_the_cookie(): void
    {
        auth::login($this->user(), 'user', true);
        [$selector] = explode('.', $_COOKIE[self::COOKIE]);

        $this->assertFalse($this->comes_back([self::COOKIE => $selector . '.' . str_repeat('a', 64)]));
        $this->assertSame('', headers::cookies()[self::COOKIE]['value']);
        $this->assertSame([], $_COOKIE);
    }

    public function test_deadline_counts_from_the_last_use(): void
    {
        config::set('auth.remember', ['days' => 10]);
        auth::open_session($user = $this->user());
        $this->assertTrue(remember_login::remember($user, 'user', self::NOW));
        $cookies = $_COOKIE;

        // Usou no 9º dia: ganha mais 10.
        $this->assertTrue($this->comes_back($cookies, self::NOW + 9 * 86400));
        $this->assertSame(self::NOW + 19 * 86400, headers::cookies()[self::COOKIE]['options']['expires']);
        $this->assertTrue($this->comes_back($cookies, self::NOW + 18 * 86400));
        $this->assertFalse($this->comes_back($cookies, self::NOW + 28 * 86400 + 1));
    }

    public function test_active_session_renews_the_deadline_once_a_day(): void
    {
        auth::open_session($user = $this->user());
        remember_login::remember($user, 'user', self::NOW);
        $token = session::token();
        $this->pdo->reset_statements();

        remember_login::resume(self::NOW + 3600);
        $this->assertSame([], $this->pdo->statements, 'renovado há pouco: nem consulta o banco');

        remember_login::resume(self::NOW + 86400);
        $this->assertSame(date('Y-m-d H:i:s', self::NOW + 31 * 86400), $this->rows()[0]['expires_at']);
        $this->assertSame($token, session::token());
    }

    public function test_absolute_limit_wins(): void
    {
        config::set('system.session.absolute_minutes', 8 * 60);
        auth::open_session($user = $this->user());
        remember_login::remember($user, 'user', self::NOW);
        $cookies = $_COOKIE;

        $this->assertTrue($this->comes_back($cookies, self::NOW + 7 * 3600));
        $this->assertSame(self::NOW, $_SESSION['__started_at'], 'conta desde o login');
        $this->assertFalse($this->comes_back($cookies, self::NOW + 8 * 3600 + 1));
    }

    public function test_two_guards_come_back_with_the_token_of_the_open_page(): void
    {
        auth::login($this->user('ana@empresa.com.br'), 'user', true);
        $userToken = session::token();
        auth::login($this->user('chefe@empresa.com.br'), 'admin', true);
        $adminToken = session::token();
        $cookies    = $_COOKIE;

        foreach ([$userToken, $adminToken] as $open) {
            $this->assertTrue($this->comes_back($cookies + ['XSRF-TOKEN' => $open]));
            $this->assertTrue(auth::check('admin'));
            $this->assertSame($open, session::token());
        }

        $this->comes_back($cookies + ['XSRF-TOKEN' => 'escolhido-por-outro']);
        $this->assertContains(session::token(), [$userToken, $adminToken]);
    }

    public function test_project_without_the_table_signs_in_as_before(): void
    {
        $user = $this->user();
        $this->pdo->exec('DROP TABLE remember_tokens');

        $this->assertTrue(auth::attempt(['email' => $user->email, 'password' => 'Contrato2026'], true));
        $this->assertTrue(auth::check());
        $this->assertArrayNotHasKey(self::COOKIE, headers::cookies());
    }

    public function test_database_failure_keeps_the_cookie(): void
    {
        auth::login($this->user(), 'user', true);
        $cookies = $_COOKIE;
        $row     = $this->rows()[0];

        $this->pdo->exec('DROP TABLE remember_tokens');
        $this->assertFalse($this->comes_back($cookies));
        $this->assertSame($cookies, $_COOKIE);

        $this->create_table();
        $this->pdo->prepare('INSERT INTO remember_tokens VALUES (?, ?, ?, ?, ?, ?, ?, ?)')->execute(array_values($row));
        $this->assertTrue($this->comes_back($cookies));
    }

    public function test_deleted_user_does_not_come_back(): void
    {
        auth::login($this->user(), 'user', true);
        $cookies = $_COOKIE;
        $this->pdo->exec('DELETE FROM users');

        $this->assertFalse($this->comes_back($cookies));
        $this->assertSame([], $this->rows());
    }

    public function test_zero_days_turns_it_off(): void
    {
        config::set('auth.remember', ['days' => 0]);
        auth::login($this->user(), 'user', true);

        $this->assertTrue(auth::check());
        $this->assertSame([], $this->rows());
        $this->assertSame([], $_COOKIE);
    }

    public function test_config_and_site_in_a_folder(): void
    {
        $this->pdo->exec('ALTER TABLE remember_tokens RENAME TO portal_devices');
        config::set('auth.remember', ['table' => 'portal_devices', 'cookie' => 'portal', 'days' => 7]);
        config::set('system.url', 'https://empresa.com.br/portal');
        url_manager::reset_cache();

        auth::login($this->user(), 'user', true);

        $sent = headers::cookies()['portal_user'];
        $this->assertSame('/portal/', $sent['options']['path']);
        $this->assertTrue($this->comes_back($_COOKIE));

        config::set('auth.remember', ['table' => 'x; DROP TABLE users']);
        $this->expectException(\InvalidArgumentException::class);
        remember_login::prune();
    }

    public function test_expired_devices_are_deleted_on_the_next_login(): void
    {
        $user = $this->user();
        auth::open_session($user);
        remember_login::remember($user, 'user', self::NOW - 31 * 86400);
        $_COOKIE = [];
        remember_login::remember($user, 'user', self::NOW);

        $this->assertCount(1, $this->rows());
    }

    public function test_published_config_has_the_same_defaults_as_the_code(): void
    {
        $stub = (require dirname(__DIR__, 2) . '/stubs/config/auth.php')['remember'];

        $this->assertSame(remember_login::table(), $stub['table']);
        $this->assertSame(remember_login::days(), $stub['days']);
        $this->assertSame(remember_login::cookie_name(), $stub['cookie'] . '_user');
    }

    // ------------------------------------------------------------------

    /** Novo acesso com estes cookies e a sessão já vencida: voltou logado? */
    private function comes_back(array $cookies, ?int $now = null): bool
    {
        $_COOKIE = $cookies;
        $this->session_over();
        remember_login::resume($now);

        return auth::check();
    }

    private function session_over(): void
    {
        $_SESSION = [];
        auth::flush_cache();
        model::flush_model_cache();
        session::forget_request_state();
        headers::capture();
    }

    private function user(string $email = 'ana@empresa.com.br'): remember_test_user
    {
        $this->pdo->prepare('INSERT INTO users (email, password) VALUES (?, ?)')->execute([$email, hash::make('Contrato2026')]);

        return remember_test_user::find((int) $this->pdo->lastInsertId());
    }

    /** @return list<array<string, mixed>> */
    private function rows(): array
    {
        return $this->pdo->query('SELECT * FROM remember_tokens ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
    }

    private function create_table(): void
    {
        $this->pdo->exec('CREATE TABLE remember_tokens (
            id INTEGER PRIMARY KEY AUTOINCREMENT, guard TEXT, user_id TEXT, selector TEXT UNIQUE,
            token TEXT, password_mark TEXT, expires_at TEXT, created_at TEXT
        )');
    }
}

class remember_test_user extends model
{
    protected string $table = 'users';

    protected bool $timestamps = false;

    protected $fillable = ['email'];

    protected $hidden = ['password'];
}
