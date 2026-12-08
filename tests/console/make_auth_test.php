<?php

namespace MUCRM\Tests\console;

use MUCRM\engine\console\make_auth_command;
use MUCRM\engine\core\config;

class make_auth_test extends console_case
{
    private const ROUTES = <<<'PHP'
<?php

use MUCRM\engine\support\facades\uri;
use MUCRM\http\web\handlers\home_handler;

uri::get('/', [home_handler::class, 'index'])->name('home');

PHP;

    /** @return array{0: int, 1: string} */
    private function make(): array
    {
        return $this->run_command(make_auth_command::class, 'make:auth');
    }

    public function test_php_stack(): void
    {
        config::set('system.stack', 'php');
        $this->put('routes/web.php', self::ROUTES);

        [$code, $output] = $this->make();
        $this->assertSame(0, $code, $output);

        $handler = $this->read('app/http/web/handlers/auth_handler.php');
        $this->assertStringContainsString("return \$this->view('auth.login')->title('Entrar');", $handler);
        $this->assertStringContainsString('login_data::validate()', $handler);
        $this->assertStringContainsString('too_many_attempts', $handler);

        $this->assertStringContainsString("'required|email|max:255|unique:users,email'", $this->read('app/http/data/register_data.php'));
        $this->assertStringContainsString("to('login.store')", $this->read('themes/default/auth/login.mucrm.php'));
        $this->assertStringContainsString("to('register.store')", $this->read('themes/default/auth/register.mucrm.php'));

        foreach (['app/http/web/handlers/auth_handler.php', 'app/http/data/login_data.php', 'app/http/data/register_data.php', 'themes/default/auth/login.mucrm.php', 'themes/default/auth/register.mucrm.php'] as $file) {
            $this->assert_php_lint($file);
        }
    }

    public function test_routes_are_added_once(): void
    {
        config::set('system.stack', 'php');
        $this->put('routes/web.php', self::ROUTES);

        $this->assertSame(0, $this->make()[0]);
        $routes = $this->read('routes/web.php');

        // Num checkout do Windows o ROUTES deste teste vem com CRLF: compara sem o \r.
        $normalized = str_replace("\r\n", "\n", $routes);

        $this->assertStringContainsString("use MUCRM\\http\\web\\handlers\\home_handler;\nuse MUCRM\\http\\web\\handlers\\auth_handler;", $normalized);
        $this->assertStringContainsString("uri::get('/entrar', [auth_handler::class, 'login'])->name('login');", $normalized);
        $this->assertStringContainsString("uri::post('/sair', [auth_handler::class, 'logout'])->name('logout');", $normalized);
        $this->assert_php_lint('routes/web.php');

        // Segunda vez: os arquivos já existem, nada muda.
        [$code] = $this->make();
        $this->assertSame(1, $code);
        $this->assertSame($routes, $this->read('routes/web.php'));
    }

    public function test_routes_keep_crlf_line_endings(): void
    {
        config::set('system.stack', 'php');
        $this->put('routes/web.php', str_replace("\n", "\r\n", str_replace("\r\n", "\n", self::ROUTES)));

        $this->assertSame(0, $this->make()[0]);
        $routes = $this->read('routes/web.php');

        // O use entra depois do último use, e nenhuma linha fica com \r\r\n ou só \n.
        $this->assertStringContainsString("use MUCRM\\http\\web\\handlers\\home_handler;\r\nuse MUCRM\\http\\web\\handlers\\auth_handler;\r\n", $routes);
        $this->assertStringNotContainsString("\r\r", $routes);
        $this->assertSame(0, preg_match('/(?<!\r)\n/', $routes));
        $this->assert_php_lint('routes/web.php');
    }

    public function test_vue_stack(): void
    {
        config::set('system.stack', 'vue');
        $this->put('themes/default/vue/app.js', '');
        $this->put('routes/web.php', self::ROUTES);

        [$code, $output] = $this->make();
        $this->assertSame(0, $code, $output);

        $this->assertStringContainsString("return inertia('auth/Login');", $this->read('app/http/web/handlers/auth_handler.php'));

        $login = $this->read('themes/default/vue/pages/auth/Login.vue');
        $this->assertStringContainsString("form.post(to('login.store')", $login);
        $this->assertStringContainsString('defineOptions({ layout: AppLayout })', $login);
        $this->read('themes/default/vue/pages/auth/Register.vue');
    }

    public function test_react_stack(): void
    {
        config::set('system.stack', 'react');
        $this->put('themes/default/react/app.jsx', '');
        $this->put('routes/web.php', self::ROUTES);

        $this->assertSame(0, $this->make()[0]);

        $this->assertStringContainsString('export default function Login()', $this->read('themes/default/react/pages/auth/Login.jsx'));
        $this->assertStringContainsString('Register.layout =', $this->read('themes/default/react/pages/auth/Register.jsx'));
    }

    private function assert_php_lint(string $relative): void
    {
        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg(base_path($relative)) . ' 2>&1', $lines, $code);

        $this->assertSame(0, $code, $relative . ': ' . implode("\n", $lines));
    }
}
