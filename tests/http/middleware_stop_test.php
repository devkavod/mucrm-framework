<?php

namespace MUCRM\Tests\http;

use MUCRM\engine\core\config;
use MUCRM\engine\core\kernel;
use MUCRM\engine\http\middleware\middleware;
use MUCRM\engine\router\router;
use MUCRM\engine\support\url_manager;
use PHPUnit\Framework\TestCase;

/**
 * Middleware que para a requisição (403 do signed, 429 do throttle, JSON do verified) já
 * respondeu: o dispatch() devolve false com get_error() null, e o kernel deixa a resposta
 * dele como está, em vez de trocar por uma página de erro (ou quebrar com 500).
 */
class middleware_stop_test extends TestCase
{
    private array $server = [];

    protected function setUp(): void
    {
        $this->server = $_SERVER;
        config::set('system.url', 'https://portal.empresa.com.br');
        url_manager::reset_cache();
        (new \ReflectionProperty(kernel::class, 'middleware'))->setValue(null, []);
        stop_test_middleware::$calls = 0;
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
        config::set('system.url', null);
        url_manager::reset_cache();
        (new \ReflectionProperty(kernel::class, 'middleware'))->setValue(null, []);
    }

    public function test_middleware_that_stops_leaves_no_error_code(): void
    {
        $router  = $this->router('GET', '/relatorios');
        $handled = false;
        $router->get('/relatorios', function () use (&$handled) {
            $handled = true;
        })->middleware(stop_test_middleware::class);

        ob_start();
        $dispatched = $router->dispatch();
        $out        = (string) ob_get_clean();

        $this->assertFalse($dispatched);
        $this->assertNull($router->get_error(), 'quem respondeu foi o middleware');
        $this->assertSame('{"message":"Limite atingido."}', $out);
        $this->assertFalse($handled, 'o handler não roda');
        $this->assertSame(1, stop_test_middleware::$calls);
    }

    public function test_missing_route_and_wrong_method_still_have_codes(): void
    {
        $router = $this->router('GET', '/nao-existe');
        $router->get('/relatorios', fn () => null);
        $this->assertFalse($router->dispatch());
        $this->assertSame(404, $router->get_error());

        $router = $this->router('GET', '/relatorios');
        $router->post('/relatorios', fn () => null);
        $this->assertFalse($router->dispatch());
        $this->assertSame(405, $router->get_error());
    }

    public function test_kernel_exits_without_error_page_when_a_middleware_answered(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/engine/core/kernel.php');
        $start  = (int) strpos($source, 'if (!$router->dispatch()) {');
        $block  = substr($source, $start, 700);

        $this->assertNotSame(0, $start);
        $this->assertMatchesRegularExpression('/if \(\$errorCode === null\) \{\s*self::terminate\(\);\s*\}/', $block);
        // O fim vem antes de limpar os buffers (que apagaria a resposta do middleware).
        $this->assertLessThan(strpos($block, 'flush_output_buffers'), strpos($block, '$errorCode === null'));
        $this->assertStringNotContainsString('get_error() ?? 404', $source);
    }

    private function router(string $method, string $uri): router
    {
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REQUEST_URI']    = $uri;

        return new router('https://portal.empresa.com.br');
    }
}

class stop_test_middleware extends middleware
{
    public static int $calls = 0;

    public function handle(): bool
    {
        self::$calls++;
        echo json_encode(['message' => 'Limite atingido.'], JSON_UNESCAPED_UNICODE);

        return false;
    }
}
