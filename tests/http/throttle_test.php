<?php

namespace MUCRM\Tests\http;

use InvalidArgumentException;
use MUCRM\engine\cache\array_cache;
use MUCRM\engine\core\config;
use MUCRM\engine\http\middleware\throttle;
use MUCRM\engine\http\rate_limit;
use MUCRM\engine\http\rate_limits;
use PHPUnit\Framework\TestCase;

/**
 * throttle: janela fixa, cabeçalhos X-RateLimit-*, 429 com Retry-After, chave por
 * usuário/IP e limitadores com nome de app/http/rate_limits.php.
 */
class throttle_test extends TestCase
{
    private array_cache $store;

    private array $server;

    private mixed $proxies;

    protected function setUp(): void
    {
        parent::setUp();

        $this->server  = $_SERVER;
        $this->proxies = config('system.trusted_proxies');
        $this->store   = new array_cache('throttle_test');

        throttle::use_store($this->store);
        rate_limits::flush_for_test();
        request()->set_user(null);

        $_SERVER['REMOTE_ADDR'] = '189.40.1.2';
    }

    protected function tearDown(): void
    {
        throttle::use_store(null);
        rate_limits::flush_for_test();
        request()->set_user(null);
        config::set('system.trusted_proxies', $this->proxies);
        $_SERVER = $this->server;

        @unlink(base_path('app/http/rate_limits.php'));

        parent::tearDown();
    }

    /** Hora fixa no começo de um minuto: a janela não vira no meio do teste. */
    private const NOW = 1_800_000_000 - (1_800_000_000 % 60);

    // ─── Parâmetros ──────────────────────────────────────────────────────────

    public function test_numeric_parameters(): void
    {
        [$name, $limits] = throttle::limits_for('60', '1');

        $this->assertSame('60,1', $name);
        $this->assertSame(60, $limits[0]->max);
        $this->assertSame(60, $limits[0]->decaySeconds);

        [, $limits] = throttle::limits_for('100', '5');
        $this->assertSame(300, $limits[0]->decaySeconds);

        // Sem minutos: 1.
        [$name, $limits] = throttle::limits_for('30');
        $this->assertSame('30,1', $name);
        $this->assertSame(60, $limits[0]->decaySeconds);
    }

    public function test_needs_a_limit(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("throttle:60,1");

        throttle::limits_for('');
    }

    public function test_invalid_minutes(): void
    {
        $this->expectException(InvalidArgumentException::class);

        throttle::limits_for('60', 'zero');
    }

    public function test_unknown_named_limiter(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Limitador 'api' não declarado");

        throttle::limits_for('api');
    }

    // ─── Janela ──────────────────────────────────────────────────────────────

    public function test_sixty_first_call_in_the_minute_is_rejected(): void
    {
        $limits = [rate_limit::per_minute(60)];

        for ($i = 1; $i <= 60; $i++) {
            $decision = throttle::check('60,1', $limits, self::NOW + 10);

            $this->assertTrue($decision['allowed'], "chamada {$i}");
            $this->assertSame((string) (60 - $i), $decision['headers']['X-RateLimit-Remaining']);
        }

        $decision = throttle::check('60,1', $limits, self::NOW + 15);

        $this->assertFalse($decision['allowed']);
        $this->assertSame([
            'X-RateLimit-Limit'     => '60',
            'X-RateLimit-Remaining' => '0',
            'Retry-After'           => '45',
            'X-RateLimit-Reset'     => (string) (self::NOW + 60),
        ], $decision['headers']);
    }

    public function test_next_window_starts_again(): void
    {
        $limits = [rate_limit::per_minute(2)];

        throttle::check('t', $limits, self::NOW);
        throttle::check('t', $limits, self::NOW + 1);
        $this->assertFalse(throttle::check('t', $limits, self::NOW + 59)['allowed']);

        $this->assertTrue(throttle::check('t', $limits, self::NOW + 60)['allowed']);
    }

    public function test_allowed_response_has_no_retry_after(): void
    {
        $headers = throttle::check('t', [rate_limit::per_minute(5)], self::NOW)['headers'];

        $this->assertSame(['X-RateLimit-Limit' => '5', 'X-RateLimit-Remaining' => '4'], $headers);
    }

    public function test_several_limits_the_tightest_wins(): void
    {
        $limits = [rate_limit::per_minute(10), rate_limit::per_hour(3)];

        $first = throttle::check('uploads', $limits, self::NOW);
        $this->assertSame('3', $first['headers']['X-RateLimit-Limit']);
        $this->assertSame('2', $first['headers']['X-RateLimit-Remaining']);

        throttle::check('uploads', $limits, self::NOW + 1);
        throttle::check('uploads', $limits, self::NOW + 2);

        $blocked = throttle::check('uploads', $limits, self::NOW + 3);

        $this->assertFalse($blocked['allowed']);
        $this->assertSame('3', $blocked['headers']['X-RateLimit-Limit']);
        $this->assertSame((string) (intdiv(self::NOW, 3600) * 3600 + 3600 - (self::NOW + 3)), $blocked['headers']['Retry-After']);
    }

    public function test_unlimited(): void
    {
        for ($i = 0; $i < 100; $i++) {
            $this->assertTrue(throttle::check('vip', [rate_limit::none()], self::NOW)['allowed']);
        }

        $this->assertSame([], throttle::check('vip', [rate_limit::none()], self::NOW)['headers']);
    }

    public function test_different_definitions_do_not_share_counters(): void
    {
        throttle::check('a', [rate_limit::per_minute(1)], self::NOW);

        $this->assertFalse(throttle::check('a', [rate_limit::per_minute(1)], self::NOW)['allowed']);
        $this->assertTrue(throttle::check('b', [rate_limit::per_minute(1)], self::NOW)['allowed']);
        $this->assertTrue(throttle::check('a', [rate_limit::per_minute(2)], self::NOW)['allowed']);
    }

    // ─── De quem é a conta ───────────────────────────────────────────────────

    public function test_anonymous_counts_by_ip(): void
    {
        $this->assertSame('ip:189.40.1.2', throttle::identity(rate_limit::per_minute(5)));
    }

    public function test_ip_comes_from_trusted_proxy(): void
    {
        config::set('system.trusted_proxies', 'private');
        $_SERVER['REMOTE_ADDR']          = '10.0.0.5';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '200.150.1.9';

        $this->assertSame('ip:200.150.1.9', throttle::identity(rate_limit::per_minute(5)));
    }

    public function test_api_user_counts_by_user(): void
    {
        request()->set_user((object) ['id' => 42]);

        $this->assertSame('user:42', throttle::identity(rate_limit::per_minute(5)));
        $this->assertSame('user:42', throttle::identity(rate_limit::per_minute(5)->by_user()));
        $this->assertSame('ip:189.40.1.2', throttle::identity(rate_limit::per_minute(5)->by_ip()));
    }

    public function test_users_have_separate_counters(): void
    {
        $limits = [rate_limit::per_minute(1)];

        request()->set_user((object) ['id' => 1]);
        $this->assertTrue(throttle::check('api', $limits, self::NOW)['allowed']);
        $this->assertFalse(throttle::check('api', $limits, self::NOW)['allowed']);

        request()->set_user((object) ['id' => 2]);
        $this->assertTrue(throttle::check('api', $limits, self::NOW)['allowed']);
    }

    public function test_custom_key(): void
    {
        $limit = rate_limit::per_day(1000)->by(fn () => 'parceiro-7');

        $this->assertSame('key:parceiro-7', throttle::identity($limit));

        // Chave vazia cai no IP.
        $this->assertSame('ip:189.40.1.2', throttle::identity(rate_limit::per_day(1)->by(fn () => '')));
    }

    // ─── Limitadores com nome ────────────────────────────────────────────────

    public function test_named_limiters_from_app_file(): void
    {
        $dir = base_path('app/http');

        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }

        file_put_contents($dir . '/rate_limits.php', <<<'PHP'
<?php

use MUCRM\engine\http\rate_limit;

return [
    'api'     => rate_limit::per_minute(60),
    'login'   => rate_limit::per_minute(5)->by_ip(),
    'uploads' => [rate_limit::per_minute(10), rate_limit::per_day(200)],
    'reports' => fn () => request()->api_user() ? rate_limit::per_minute(100) : rate_limit::per_minute(10),
];
PHP);

        rate_limits::flush_for_test();

        [$name, $limits] = throttle::limits_for('api');
        $this->assertSame('api', $name);
        $this->assertSame(60, $limits[0]->max);

        $this->assertSame('ip', throttle::limits_for('login')[1][0]->by);
        $this->assertCount(2, throttle::limits_for('uploads')[1]);

        // A função roda a cada requisição.
        $this->assertSame(10, throttle::limits_for('reports')[1][0]->max);
        request()->set_user((object) ['id' => 1]);
        $this->assertSame(100, throttle::limits_for('reports')[1][0]->max);
    }

    public function test_define_in_code(): void
    {
        rate_limits::define('webhooks', rate_limit::per_second(20));

        $this->assertTrue(rate_limits::has('webhooks'));
        $this->assertSame(20, throttle::limits_for('webhooks')[1][0]->max);
        $this->assertSame(1, throttle::limits_for('webhooks')[1][0]->decaySeconds);
    }

    public function test_invalid_named_definition(): void
    {
        rate_limits::define('quebrado', fn () => 60);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('deve devolver rate_limit');

        throttle::limits_for('quebrado');
    }

    // ─── Middleware ──────────────────────────────────────────────────────────

    public function test_middleware_rejects_with_json_message(): void
    {
        $_SERVER['HTTP_ACCEPT'] = 'application/json';
        $_SERVER['REQUEST_URI'] = '/api/pedidos';

        $middleware = new throttle();

        $this->assertTrue($middleware->handle('1', '1'));

        ob_start();
        $allowed = $middleware->handle('1', '1');
        $body    = (string) ob_get_clean();

        $this->assertFalse($allowed);
        $this->assertStringContainsString('Muitas requisições', json_decode($body, true)['message']);
    }

    public function test_rate_limit_constructors(): void
    {
        $this->assertSame([5, 1], [rate_limit::per_second(5)->max, rate_limit::per_second(5)->decaySeconds]);
        $this->assertSame(600, rate_limit::per_minute(5, 10)->decaySeconds);
        $this->assertSame(7200, rate_limit::per_hour(5, 2)->decaySeconds);
        $this->assertSame(86400, rate_limit::per_day(5)->decaySeconds);
        $this->assertSame(1, rate_limit::per_minute(0)->max);
        $this->assertTrue(rate_limit::none()->unlimited);
        $this->assertTrue(rate_limit::none()->by_ip()->unlimited);
    }
}
