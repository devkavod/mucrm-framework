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
        $this->assertStringContainsString("return \$this->view('auth.login')->title('Sign in');", $handler);
        $this->assertStringContainsString('login_data::validate()', $handler);
        $this->assertStringContainsString('too_many_attempts', $handler);

        $this->assertStringContainsString("'required|email|max:255|unique:users,email'", $this->read('app/http/data/register_data.php'));
        $this->assertStringContainsString("to('login.store')", $this->read('themes/default/auth/login.mucrm.php'));
        $this->assertStringContainsString("to('register.store')", $this->read('themes/default/auth/register.mucrm.php'));

        foreach (['app/http/web/handlers/auth_handler.php', 'app/http/data/login_data.php', 'app/http/data/register_data.php', 'themes/default/auth/login.mucrm.php', 'themes/default/auth/register.mucrm.php'] as $file) {
            $this->assert_php_lint($file);
        }
    }

    public function test_php_stack_creates_password_and_verification_files(): void
    {
        config::set('system.stack', 'php');
        $this->put('routes/web.php', self::ROUTES);

        [$code, $output] = $this->make();
        $this->assertSame(0, $code, $output);

        $files = [
            'app/http/web/handlers/password_handler.php',
            'app/http/web/handlers/verification_handler.php',
            'app/http/data/forgot_password_data.php',
            'app/http/data/reset_password_data.php',
            'app/shared/mailers/reset_password_mail.php',
            'app/shared/mailers/verify_email_mail.php',
            'themes/default/emails/auth/reset_password.mucrm.php',
            'themes/default/emails/auth/verify_email.mucrm.php',
            'themes/default/auth/forgot_password.mucrm.php',
            'themes/default/auth/reset_password.mucrm.php',
            'themes/default/auth/verify_email.mucrm.php',
        ];

        foreach ($files as $file) {
            $this->assert_php_lint($file);
            $this->assertStringContainsString($file, str_replace('\\', '/', $output), 'a saída lista o arquivo');
        }

        $password = $this->read('app/http/web/handlers/password_handler.php');
        $this->assertStringContainsString("return \$this->view('auth.forgot_password')->title('Forgot password');", $password);
        $this->assertStringContainsString('password_reset::send_link(', $password);
        $this->assertStringContainsString('password_reset::reset(', $password);
        $this->assertStringContainsString('mailer::queue(', $password);
        $this->assertStringContainsString("'password-reset:' . request()->ip()", $password);
        // A mesma mensagem com ou sem conta: o handler não olha o resultado do send_link.
        $this->assertStringNotContainsString("'unknown'", $password);
        $this->assertStringNotContainsString('$result = password_reset::send_link', $password);
        $this->assertSame(1, substr_count($password, 'If there is an account with this email'));

        $verification = $this->read('app/http/web/handlers/verification_handler.php');
        $this->assertStringContainsString('email_verification::verify($user, $hash)', $verification);
        $this->assertStringContainsString('public static function send_link(object $user)', $verification);

        // O cadastro manda o link de confirmação e usa a regra password.
        $this->assertStringContainsString('verification_handler::send_link($user);', $this->read('app/http/web/handlers/auth_handler.php'));
        $register = $this->read('app/http/data/register_data.php');
        $this->assertStringContainsString("'password'              => 'required|password',", $register);
        $this->assertStringNotContainsString('min:8', $register);
        $this->assertStringContainsString("'required|password'", $this->read('app/http/data/reset_password_data.php'));

        // Login com "esqueci a senha"; o e-mail de senha mostra o link e o prazo.
        $this->assertStringContainsString("to('password.request')", $this->read('themes/default/auth/login.mucrm.php'));
        $mail = $this->read('themes/default/emails/auth/reset_password.mucrm.php');
        $this->assertStringContainsString('e($link)', $mail);
        $this->assertStringContainsString('(int) $minutes', $mail);
        $this->assertStringContainsString("'emails.auth.reset_password'", $this->read('app/shared/mailers/reset_password_mail.php'));

        // As três migrations, em ordem.
        $migrations = array_map('basename', glob(base_path('database/migrations') . '/*.php'));
        sort($migrations);
        $this->assertCount(3, $migrations);
        $this->assertStringEndsWith('_create_password_reset_tokens_table.php', $migrations[0]);
        $this->assertStringEndsWith('_add_email_verified_at_to_users_table.php', $migrations[1]);
        $this->assertStringEndsWith('_create_remember_tokens_table.php', $migrations[2]);

        foreach ($migrations as $migration) {
            $this->assert_php_lint('database/migrations/' . $migration);
        }

        $this->assertStringContainsString("schema::has_column('users', 'email_verified_at')", $this->read('database/migrations/' . $migrations[1]));
    }

    public function test_existing_migration_is_not_created_again(): void
    {
        config::set('system.stack', 'php');
        $this->put('routes/web.php', self::ROUTES);
        $this->put('database/migrations/2024_05_01_000000_create_password_reset_tokens_table.php', "<?php\n");

        $this->assertSame(0, $this->make()[0]);

        $this->assertCount(1, glob(base_path('database/migrations') . '/*_create_password_reset_tokens_table.php'));
        $this->assertCount(1, glob(base_path('database/migrations') . '/*_add_email_verified_at_to_users_table.php'));
    }

    public function test_password_and_verification_routes(): void
    {
        config::set('system.stack', 'php');
        $this->put('routes/web.php', self::ROUTES);

        $this->assertSame(0, $this->make()[0]);
        $routes = str_replace("\r\n", "\n", $this->read('routes/web.php'));

        $this->assertStringContainsString("use MUCRM\\http\\web\\handlers\\auth_handler;\nuse MUCRM\\http\\web\\handlers\\password_handler;\nuse MUCRM\\http\\web\\handlers\\verification_handler;", $routes);
        $this->assertStringContainsString("uri::get('/forgot-password', [password_handler::class, 'forgot'])->name('password.request');", $routes);
        $this->assertStringContainsString("uri::post('/forgot-password', [password_handler::class, 'send'])->name('password.email');", $routes);
        $this->assertStringContainsString("uri::get('/reset-password/{token}', [password_handler::class, 'edit'])->name('password.reset');", $routes);
        $this->assertStringContainsString("uri::post('/reset-password', [password_handler::class, 'update'])->name('password.update');", $routes);
        $this->assertStringContainsString("->name('verification.notice')->middleware('auth:user');", $routes);
        $this->assertStringContainsString("uri::get('/email/verify/{id:int}/{hash}', [verification_handler::class, 'verify'])->name('verification.verify')->middleware('signed');", $routes);
        $this->assertStringContainsString("->name('verification.send')->middleware('auth:user');", $routes);
        $this->assertSame(\MUCRM\engine\auth\email_verification::ROUTE, 'verification.verify');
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
        $this->assertStringContainsString("uri::get('/login', [auth_handler::class, 'login'])->name('login');", $normalized);
        $this->assertStringContainsString("uri::post('/logout', [auth_handler::class, 'logout'])->name('logout');", $normalized);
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
        $this->assertStringContainsString("to('password.request')", $login);
        $this->read('themes/default/vue/pages/auth/Register.vue');

        $this->assertStringContainsString("form.post(to('password.email'))", $this->read('themes/default/vue/pages/auth/ForgotPassword.vue'));
        $reset = $this->read('themes/default/vue/pages/auth/ResetPassword.vue');
        $this->assertStringContainsString('token: props.token', $reset);
        $this->assertStringContainsString("form.post(to('password.update')", $reset);
        $this->assertStringContainsString("to('verification.send')", $this->read('themes/default/vue/pages/auth/VerifyEmail.vue'));

        $handler = $this->read('app/http/web/handlers/password_handler.php');
        $this->assertStringContainsString("return inertia('auth/ForgotPassword');", $handler);
        $this->assertStringContainsString("return inertia('auth/ResetPassword', ['token' => \$token, 'email' => (string) request('email')]);", $handler);
        $this->assertStringContainsString("return inertia('auth/VerifyEmail', ['email' => \$user->email]);", $this->read('app/http/web/handlers/verification_handler.php'));
        $this->assert_php_lint('app/http/web/handlers/password_handler.php');
        $this->assert_php_lint('app/http/web/handlers/verification_handler.php');

        // Os e-mails ficam no tema mesmo com vue.
        $this->assert_php_lint('themes/default/emails/auth/reset_password.mucrm.php');
    }

    public function test_react_stack(): void
    {
        config::set('system.stack', 'react');
        $this->put('themes/default/react/app.jsx', '');
        $this->put('routes/web.php', self::ROUTES);

        $this->assertSame(0, $this->make()[0]);

        $this->assertStringContainsString('export default function Login()', $this->read('themes/default/react/pages/auth/Login.jsx'));
        $this->assertStringContainsString('Register.layout =', $this->read('themes/default/react/pages/auth/Register.jsx'));
        $this->assertStringContainsString('export default function ForgotPassword()', $this->read('themes/default/react/pages/auth/ForgotPassword.jsx'));
        $this->assertStringContainsString('export default function ResetPassword({ token, email })', $this->read('themes/default/react/pages/auth/ResetPassword.jsx'));
        $this->assertStringContainsString('VerifyEmail.layout =', $this->read('themes/default/react/pages/auth/VerifyEmail.jsx'));
        $this->assertStringContainsString('const { flash } = usePage()', $this->read('themes/default/react/pages/auth/Login.jsx'));
    }

    private function assert_php_lint(string $relative): void
    {
        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg(base_path($relative)) . ' 2>&1', $lines, $code);

        $this->assertSame(0, $code, $relative . ': ' . implode("\n", $lines));
    }
}
