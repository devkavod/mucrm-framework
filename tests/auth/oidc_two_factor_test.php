<?php

namespace MUCRM\Tests\auth;

use MUCRM\engine\auth\jwt;
use MUCRM\engine\auth\oidc_identity;
use MUCRM\engine\auth\oidc_provider;
use MUCRM\engine\auth\totp;
use MUCRM\engine\auth\two_factor;
use MUCRM\engine\support\auth\auth;
use MUCRM\engine\support\session;
use PHPUnit\Framework\TestCase;

/**
 * OIDC (id_token) e segundo fator TOTP.
 */
class oidc_two_factor_test extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        session::start();
        two_factor::clear('user');
        auth::logout('user');
        unset($_SESSION['user_id'], $_SESSION['__auth_guards']);
    }

    protected function tearDown(): void
    {
        two_factor::clear('user');
        auth::logout('user');
        parent::tearDown();
    }

    public function test_totp_code_is_stable_and_verifiable(): void
    {
        $secret = totp::secret();
        $ts     = 1_700_000_000;
        $code   = totp::code($secret, $ts);

        $this->assertSame(6, strlen($code));
        $this->assertTrue(totp::verify($secret, $code, 0, $ts));
        $this->assertFalse(totp::verify($secret, '000000', 0, $ts));
        $this->assertStringContainsString('otpauth://totp/', totp::provisioning_uri($secret, 'a@b.com', 'MUCRM'));
    }

    public function test_oidc_identity_from_id_token_with_static_key(): void
    {
        $key = 'oidc-test-hmac-secret';
        $now = time();
        $token = jwt::encode([
            'iss'   => 'https://issuer.exemplo.com',
            'aud'   => 'client-1',
            'sub'   => 'user-42',
            'email' => 'ana@exemplo.com',
            'nonce' => 'n-1',
            'exp'   => $now + 600,
            'iat'   => $now,
        ], $key);

        $provider = (new oidc_provider(
            'https://issuer.exemplo.com',
            'client-1',
            'secret',
            'https://app.exemplo.com/callback',
            'https://issuer.exemplo.com/authorize',
            'https://issuer.exemplo.com/token',
        ))->with_static_key($key);

        $identity = $provider->identity_from_id_token($token, 'n-1');

        $this->assertSame('user-42', $identity->subject);
        $this->assertSame('ana@exemplo.com', $identity->email);
        $this->assertSame('https://issuer.exemplo.com', $identity->issuer);
    }

    public function test_authorization_url_contains_openid_params(): void
    {
        $provider = new oidc_provider(
            'https://issuer.exemplo.com',
            'client-1',
            'secret',
            'https://app.exemplo.com/callback',
            'https://issuer.exemplo.com/authorize',
            'https://issuer.exemplo.com/token',
        );

        $url = $provider->authorization_url('state-x', 'nonce-y');

        $this->assertStringContainsString('client_id=client-1', $url);
        $this->assertStringContainsString('state=state-x', $url);
        $this->assertStringContainsString('nonce=nonce-y', $url);
        $this->assertStringContainsString('response_type=code', $url);
    }

    public function test_login_from_oidc_creates_session(): void
    {
        $user = new oidc_probe_user(7, 'ana@exemplo.com');

        $ok = auth::login_from_oidc(
            new oidc_identity('sub', 'ana@exemplo.com', [], 'https://iss'),
            static fn (): object => $user,
        );

        $this->assertTrue($ok);
        $this->assertTrue(auth::check('user'));
        $this->assertSame(7, $_SESSION['user_id']);
    }

    public function test_login_from_oidc_with_2fa_does_not_create_session(): void
    {
        $user = new oidc_probe_user(8, 'bob@exemplo.com', totp::secret(), '2026-01-01 00:00:00');

        $ok = auth::login_from_oidc(
            new oidc_identity('sub', 'bob@exemplo.com', [], 'https://iss'),
            static fn (): object => $user,
        );

        $this->assertFalse($ok);
        $this->assertFalse(auth::check('user'));
        $this->assertSame('8', two_factor::pending('user'));
    }

    public function test_password_attempt_path_challenges_when_2fa_enabled(): void
    {
        $user = new oidc_probe_user(9, 'c@exemplo.com', totp::secret(), '2026-01-01');
        $this->assertTrue(two_factor::enabled($user));

        two_factor::challenge($user, 'user');
        $this->assertSame('9', two_factor::pending('user'));
        $this->assertFalse(auth::check('user'));
    }
}

/**
 * Usuário mínimo para login OIDC / 2FA (sem banco).
 */
class oidc_probe_user
{
    public function __construct(
        public int $id,
        public string $email,
        public ?string $two_factor_secret = null,
        public ?string $two_factor_confirmed_at = null,
    ) {
    }

    public function get_primary_key(): string
    {
        return 'id';
    }
}
