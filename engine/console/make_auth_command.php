<?php

namespace MUCRM\engine\console;

use MUCRM\engine\core\kernel;
use MUCRM\engine\support\stack;

/**
 * make:auth — login, cadastro, sair, "esqueci a senha" e confirmação de e-mail, prontos
 * para editar, na stack do projeto.
 *
 *   php mucrm make:auth
 *
 * Cria:
 *   app/http/web/handlers/auth_handler.php          login, cadastro e sair
 *   app/http/web/handlers/password_handler.php      esqueci a senha / nova senha
 *   app/http/web/handlers/verification_handler.php  confirme seu e-mail
 *   app/http/data/*_data.php                        regras dos formulários
 *   app/shared/mailers/*_mail.php                   e-mails do link de senha e de confirmação
 *   themes/{tema}/emails/auth/*.mucrm.php           corpo dos e-mails
 *   themes/{tema}/auth/*.mucrm.php                  (stack php)  ou  pages/auth/*.vue / .jsx
 *   database/migrations/..._create_password_reset_tokens_table.php
 *   database/migrations/..._add_email_verified_at_to_users_table.php
 * e acrescenta as rotas no routes/web.php.
 *
 * Usa a tabela users e o model app/shared/models/user.php que já vêm no projeto. O login
 * tem limite de 5 tentativas por minuto (por e-mail e IP); o pedido de link de senha, 5
 * por minuto por IP, sempre com a mesma resposta (não revela quem tem conta). Os e-mails
 * vão pela fila (php mucrm jobs:work).
 *
 * Se algum arquivo já existir, nada é criado.
 */
final class make_auth_command
{
    /**
     * @param list<string> $argv Argumentos no formato do CLI: [0 => 'mucrm', 1 => comando, 2.. => argumentos].
     */
    public function handle(array $argv, output $out): int
    {
        try {
            $stack    = generator::stack();
            $theme    = generator::theme();
            $login    = generator::page('auth/Login', null, $stack);
            $register = generator::page('auth/Register', null, $stack);
            $forgot   = generator::page('auth/ForgotPassword', null, $stack);
            $reset    = generator::page('auth/ResetPassword', null, $stack);
            $notice   = generator::page('auth/VerifyEmail', null, $stack);
            $pages    = [$login, $register, $forgot, $reset, $notice];

            $handlers     = kernel::base_path('app/http/web/handlers');
            $handler      = $handlers . '/auth_handler.php';
            $loginData    = generator::place('data', 'login_data');
            $registerData = generator::place('data', 'register_data');
            $forgotData   = generator::place('data', 'forgot_password_data');
            $resetData    = generator::place('data', 'reset_password_data');
            $mailers      = kernel::base_path('app/shared/mailers');
            $mailViews    = kernel::base_path("themes/{$theme}/emails/auth");

            $files = [
                $handler                                  => $this->handler_stub($stack, $login['name'], $register['name']),
                $handlers . '/password_handler.php'       => make_auth_stubs::password_handler($stack, $forgot['name'], $reset['name']),
                $handlers . '/verification_handler.php'   => make_auth_stubs::verification_handler($stack, $notice['name']),
                $loginData['path']                        => $this->login_data_stub($loginData['namespace']),
                $registerData['path']                     => $this->register_data_stub($registerData['namespace']),
                $forgotData['path']                       => make_auth_stubs::forgot_password_data($forgotData['namespace']),
                $resetData['path']                        => make_auth_stubs::reset_password_data($resetData['namespace']),
                $mailers . '/reset_password_mail.php'     => make_auth_stubs::reset_password_mail(),
                $mailers . '/verify_email_mail.php'       => make_auth_stubs::verify_email_mail(),
                $mailViews . '/reset_password.mucrm.php'  => make_auth_stubs::reset_password_mail_view(),
                $mailViews . '/verify_email.mucrm.php'    => make_auth_stubs::verify_email_mail_view(),
                $login['path']                            => $this->login_page($stack),
                $register['path']                         => $this->register_page($stack),
                $forgot['path']                           => make_auth_stubs::forgot_page($stack),
                $reset['path']                            => make_auth_stubs::reset_page($stack),
                $notice['path']                           => make_auth_stubs::verify_page($stack),
            ];

            // Migrations: só as que o projeto ainda não tem (um nome igual já basta).
            $migrations = [
                'create_password_reset_tokens_table'   => make_auth_stubs::password_tokens_migration(),
                'add_email_verified_at_to_users_table' => make_auth_stubs::email_verified_migration(),
            ];
            $second = 0;

            foreach ($migrations as $slug => $contents) {
                $path = $this->migration_path($slug, $second++);

                if ($path !== null) {
                    $files[$path] = $contents;
                }
            }

            $legacy = array_values(array_filter(array_map(fn (array $page) => $page['legacy'] ?? null, $pages)));

            scaffolding::write_files($files, $legacy);

            foreach (array_keys($files) as $path) {
                $out->line('Criado: ' . scaffolding::relative($path));
            }

            $this->add_routes($out);

            $out->line();
            $out->line('Pronto: /entrar, /cadastro, /sair, /esqueci-a-senha e /email/verificar.');
            $out->line('Rode php mucrm migrate e deixe php mucrm jobs:work rodando (os e-mails vão pela fila).');
            $out->line("Proteja rotas com o middleware 'auth:user' e, para exigir e-mail confirmado, 'verified'.");

            return 0;
        } catch (\Throwable $e) {
            return scaffolding::fail($out, $e, $this->usage(...));
        }
    }

    /**
     * Caminho de uma migration nova em database/migrations, ou null se o projeto já tem
     * uma com o mesmo nome (de outra data). $offset separa os horários de duas migrations
     * criadas no mesmo segundo, para a ordem ficar certa.
     */
    private function migration_path(string $slug, int $offset): ?string
    {
        $dir = kernel::base_path('database/migrations');

        if (glob($dir . '/*_' . $slug . '.php') !== []) {
            return null;
        }

        return $dir . '/' . date('Y_m_d_His', time() + $offset) . '_' . $slug . '.php';
    }

    /**
     * Acrescenta as rotas no fim do routes/web.php (uma vez só).
     */
    private function add_routes(output $out): void
    {
        $file = kernel::base_path('routes/web.php');

        if (!is_file($file)) {
            $out->line('');
            $out->line('Sem routes/web.php: adicione as rotas abaixo onde preferir.');
            $out->line($this->routes());

            return;
        }

        $contents = (string) file_get_contents($file);

        if (str_contains($contents, 'auth_handler')) {
            $out->line('Rotas: routes/web.php já usa o auth_handler (nada mudou).');

            return;
        }

        $eol = str_contains($contents, "\r\n") ? "\r\n" : "\n";
        $use = implode($eol, [
            'use MUCRM\\http\\web\\handlers\\auth_handler;',
            'use MUCRM\\http\\web\\handlers\\password_handler;',
            'use MUCRM\\http\\web\\handlers\\verification_handler;',
        ]);

        // O use entra depois do último use do arquivo (ou depois do <?php).
        // O match termina no ';', então a quebra de linha (\n ou \r\n) fica onde estava.
        if (preg_match_all('/^use [^;\r\n]+;/m', $contents, $matches, PREG_OFFSET_CAPTURE)) {
            $last     = end($matches[0]);
            $position = $last[1] + strlen($last[0]);
            $contents = substr($contents, 0, $position) . $eol . $use . substr($contents, $position);
        } else {
            $contents = preg_replace('/^<\?php\s*/', '<?php' . $eol . $eol . $use . $eol . $eol, $contents, 1);
        }

        // As rotas são normalizadas para \n antes de usar a quebra do arquivo: num checkout
        // com CRLF o próprio texto já viria com \r\n e viraria \r\r\n.
        $routes   = str_replace("\r\n", "\n", $this->routes());
        $contents = rtrim($contents) . $eol . $eol . str_replace("\n", $eol, $routes) . $eol;

        file_put_contents($file, $contents);
        $out->line('Rotas:  routes/web.php (/entrar, /cadastro, /sair, /esqueci-a-senha, /redefinir-senha, /email/verificar)');
    }

    private function routes(): string
    {
        return <<<'PHP'
// Login, cadastro e sair (php mucrm make:auth)
uri::get('/entrar', [auth_handler::class, 'login'])->name('login');
uri::post('/entrar', [auth_handler::class, 'authenticate'])->name('login.store');
uri::get('/cadastro', [auth_handler::class, 'register'])->name('register');
uri::post('/cadastro', [auth_handler::class, 'store'])->name('register.store');
uri::post('/sair', [auth_handler::class, 'logout'])->name('logout');

// Esqueci a senha: link por e-mail, de uso único e com prazo
uri::get('/esqueci-a-senha', [password_handler::class, 'forgot'])->name('password.request');
uri::post('/esqueci-a-senha', [password_handler::class, 'send'])->name('password.email');
uri::get('/redefinir-senha/{token}', [password_handler::class, 'edit'])->name('password.reset');
uri::post('/redefinir-senha', [password_handler::class, 'update'])->name('password.update');

// Confirmação de e-mail (rotas que exigem: middleware 'verified')
uri::get('/email/verificar', [verification_handler::class, 'notice'])->name('verification.notice')->middleware('auth:user');
uri::get('/email/verificar/{id:int}/{hash}', [verification_handler::class, 'verify'])->name('verification.verify')->middleware('signed');
uri::post('/email/reenviar', [verification_handler::class, 'resend'])->name('verification.send')->middleware('auth:user');
PHP;
    }

    private function handler_stub(string $stack, string $loginPage, string $registerPage): string
    {
        $showLogin = $stack === stack::PHP
            ? "return \$this->view('{$loginPage}')->title('Entrar');"
            : "return inertia('{$loginPage}');";

        $showRegister = $stack === stack::PHP
            ? "return \$this->view('{$registerPage}')->title('Criar conta');"
            : "return inertia('{$registerPage}');";

        return <<<PHP
<?php

/**
 * Gerado pelo MUCRM Framework (php mucrm make:auth).
 * Em caso de dúvidas, acesse: https://mucrm.com.br/docs
 */

namespace MUCRM\\http\\web\\handlers;

use MUCRM\\engine\\support\\auth\\auth;
use MUCRM\\engine\\support\\{hash, rate_limiter};
use MUCRM\\http\\data\\{login_data, register_data};
use MUCRM\\http\\handler;
use MUCRM\\shared\\models\\user;

/**
 * Login, cadastro e sair do site (guard 'user').
 */
class auth_handler extends handler
{
    /** Quantas tentativas de login erradas por minuto, por e-mail e IP. */
    private const MAX_ATTEMPTS = 5;

    /** GET /entrar */
    public function login()
    {
        if (auth::check('user')) {
            res()->to('home');
        }

        {$showLogin}
    }

    /** POST /entrar */
    public function authenticate()
    {
        \$data    = login_data::validate();
        \$limiter = new rate_limiter();
        \$key     = 'login:' . mb_strtolower(trim(\$data['email'])) . '|' . request()->ip();

        if (\$limiter->too_many_attempts(\$key, self::MAX_ATTEMPTS)) {
            \$seconds = \$limiter->available_in(\$key);
            res()->with_input('email', "Muitas tentativas. Tente de novo em {\$seconds} segundos.")->back();
        }

        if (!auth::attempt(['email' => \$data['email'], 'password' => \$data['password']], (bool) request('remember'))) {
            \$limiter->hit(\$key, 60);
            res()->with_input('email', 'E-mail ou senha incorretos.')->back();
        }

        \$limiter->clear(\$key);

        res()->success('Bem-vindo, ' . auth('user')->name . '!')->to('home');
    }

    /** GET /cadastro */
    public function register()
    {
        if (auth::check('user')) {
            res()->to('home');
        }

        {$showRegister}
    }

    /** POST /cadastro */
    public function store()
    {
        \$data = register_data::validate();

        \$user = user::create([
            'name'     => trim(\$data['name']),
            'email'    => mb_strtolower(trim(\$data['email'])),
            'password' => hash::make(\$data['password']),
        ]);

        auth::login(\$user, 'user');

        // Link de confirmação do e-mail (vai pela fila).
        verification_handler::send_link(\$user);

        res()->success('Conta criada. Enviamos um link para confirmar seu e-mail.')->to('home');
    }

    /** POST /sair */
    public function logout()
    {
        auth::logout('user');

        res()->to('home');
    }
}

PHP;
    }

    private function login_data_stub(string $namespace): string
    {
        return <<<PHP
<?php

/**
 * Gerado pelo MUCRM Framework (php mucrm make:auth).
 */

namespace {$namespace};

use MUCRM\\engine\\http\\data;

/**
 * Formulário de login. No handler: \$data = login_data::validate();
 */
class login_data extends data
{
    public function rules(): array
    {
        return [
            'email'    => 'required|email|max:255',
            'password' => 'required',
        ];
    }

    public function messages(): array
    {
        return [
            'email.required'    => 'Informe o e-mail.',
            'email.email'       => 'Este e-mail não parece válido.',
            'password.required' => 'Informe a senha.',
        ];
    }
}

PHP;
    }

    private function register_data_stub(string $namespace): string
    {
        return <<<PHP
<?php

/**
 * Gerado pelo MUCRM Framework (php mucrm make:auth).
 */

namespace {$namespace};

use MUCRM\\engine\\http\\data;

/**
 * Formulário de cadastro. No handler: \$data = register_data::validate();
 *
 * A regra 'password' segue config auth.password (tamanho mínimo, números, símbolos...).
 */
class register_data extends data
{
    public function rules(): array
    {
        return [
            'name'                  => 'required|max:80',
            'email'                 => 'required|email|max:255|unique:users,email',
            'password'              => 'required|password',
            'password_confirmation' => 'required|match:password',
        ];
    }

    public function messages(): array
    {
        return [
            'name.required'               => 'Informe seu nome.',
            'email.required'              => 'Informe o e-mail.',
            'email.email'                 => 'Este e-mail não parece válido.',
            'email.unique'                => 'Já existe uma conta com este e-mail.',
            'password.required'           => 'Crie uma senha.',
            'password_confirmation.match' => 'As senhas não conferem.',
        ];
    }
}

PHP;
    }

    private function login_page(string $stack): string
    {
        return match ($stack) {
            stack::PHP => <<<'PHP'
<?php // Login. Handler: app/http/web/handlers/auth_handler.php ?>
<?php $flash = flash_message(); ?>

<main style="width: 100%; max-width: 380px;">
    <h1 style="margin: 0 0 24px; color: #f8fafc;">Entrar</h1>

    <?php if ($flash): ?>
        <p style="color: <?= $flash['type'] === 'success' ? '#4ade80' : '#f87171' ?>;"><?= e($flash['message']) ?></p>
    <?php endif; ?>

    <form method="post" action="<?= e(to('login.store')) ?>">
        <?= csrf() ?>

        <label style="display: block; margin-bottom: 16px;">
            E-mail
            <input type="email" name="email" value="<?= e(old('email')) ?>" autocomplete="email" required style="display: block; width: 100%; padding: 8px;" />
            <small style="color: #f87171;"><?= e(error('email')) ?></small>
        </label>

        <label style="display: block; margin-bottom: 16px;">
            Senha
            <input type="password" name="password" autocomplete="current-password" required style="display: block; width: 100%; padding: 8px;" />
            <small style="color: #f87171;"><?= e(error('password')) ?></small>
        </label>

        <label style="display: block; margin-bottom: 24px;">
            <input type="checkbox" name="remember" value="1" /> Manter conectado
        </label>

        <button type="submit" style="width: 100%; padding: 10px;">Entrar</button>
    </form>

    <p><a href="<?= e(to('password.request')) ?>">Esqueci a senha</a></p>
    <p>Não tem conta? <a href="<?= e(to('register')) ?>">Criar conta</a></p>
</main>

PHP,
            stack::VUE => <<<'VUE'
<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3'
import { to } from '@mucrm/url'
import AppLayout from '@/layouts/AppLayout.vue'

defineOptions({ layout: AppLayout })

const form = useForm({
    email: '',
    password: '',
    remember: false,
})

function submit() {
    form.post(to('login.store'), {
        onFinish: () => form.reset('password'),
    })
}
</script>

<template>
    <Head title="Entrar" />

    <main class="mx-auto w-full max-w-sm py-12">
        <h1 class="mb-6 text-2xl font-bold">Entrar</h1>

        <p v-if="$page.flash?.success" class="mb-4 text-sm text-green-600">{{ $page.flash.success }}</p>

        <form class="space-y-4" @submit.prevent="submit">
            <label class="block">
                <span class="text-sm">E-mail</span>
                <input v-model="form.email" type="email" autocomplete="email" required class="mt-1 block w-full rounded border px-3 py-2" />
                <small v-if="form.errors.email" class="text-red-600">{{ form.errors.email }}</small>
            </label>

            <label class="block">
                <span class="text-sm">Senha</span>
                <input v-model="form.password" type="password" autocomplete="current-password" required class="mt-1 block w-full rounded border px-3 py-2" />
                <small v-if="form.errors.password" class="text-red-600">{{ form.errors.password }}</small>
            </label>

            <label class="flex items-center gap-2 text-sm">
                <input v-model="form.remember" type="checkbox" />
                Manter conectado
            </label>

            <button type="submit" class="w-full rounded bg-black px-3 py-2 text-white" :disabled="form.processing">Entrar</button>
        </form>

        <p class="mt-6 text-sm">
            <Link :href="to('password.request')" class="underline">Esqueci a senha</Link>
        </p>
        <p class="mt-2 text-sm">
            Não tem conta? <Link :href="to('register')" class="underline">Criar conta</Link>
        </p>
    </main>
</template>

VUE,
            default => $this->react_login(),
        };
    }

    private function register_page(string $stack): string
    {
        return match ($stack) {
            stack::PHP => <<<'PHP'
<?php // Cadastro. Handler: app/http/web/handlers/auth_handler.php ?>

<main style="width: 100%; max-width: 380px;">
    <h1 style="margin: 0 0 24px; color: #f8fafc;">Criar conta</h1>

    <form method="post" action="<?= e(to('register.store')) ?>">
        <?= csrf() ?>

        <label style="display: block; margin-bottom: 16px;">
            Nome
            <input type="text" name="name" value="<?= e(old('name')) ?>" autocomplete="name" required style="display: block; width: 100%; padding: 8px;" />
            <small style="color: #f87171;"><?= e(error('name')) ?></small>
        </label>

        <label style="display: block; margin-bottom: 16px;">
            E-mail
            <input type="email" name="email" value="<?= e(old('email')) ?>" autocomplete="email" required style="display: block; width: 100%; padding: 8px;" />
            <small style="color: #f87171;"><?= e(error('email')) ?></small>
        </label>

        <label style="display: block; margin-bottom: 16px;">
            Senha
            <input type="password" name="password" autocomplete="new-password" required style="display: block; width: 100%; padding: 8px;" />
            <small style="color: #f87171;"><?= e(error('password')) ?></small>
        </label>

        <label style="display: block; margin-bottom: 24px;">
            Repita a senha
            <input type="password" name="password_confirmation" autocomplete="new-password" required style="display: block; width: 100%; padding: 8px;" />
            <small style="color: #f87171;"><?= e(error('password_confirmation')) ?></small>
        </label>

        <button type="submit" style="width: 100%; padding: 10px;">Criar conta</button>
    </form>

    <p>Já tem conta? <a href="<?= e(to('login')) ?>">Entrar</a></p>
</main>

PHP,
            stack::VUE => <<<'VUE'
<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3'
import { to } from '@mucrm/url'
import AppLayout from '@/layouts/AppLayout.vue'

defineOptions({ layout: AppLayout })

const form = useForm({
    name: '',
    email: '',
    password: '',
    password_confirmation: '',
})

function submit() {
    form.post(to('register.store'), {
        onFinish: () => form.reset('password', 'password_confirmation'),
    })
}
</script>

<template>
    <Head title="Criar conta" />

    <main class="mx-auto w-full max-w-sm py-12">
        <h1 class="mb-6 text-2xl font-bold">Criar conta</h1>

        <form class="space-y-4" @submit.prevent="submit">
            <label class="block">
                <span class="text-sm">Nome</span>
                <input v-model="form.name" type="text" autocomplete="name" required class="mt-1 block w-full rounded border px-3 py-2" />
                <small v-if="form.errors.name" class="text-red-600">{{ form.errors.name }}</small>
            </label>

            <label class="block">
                <span class="text-sm">E-mail</span>
                <input v-model="form.email" type="email" autocomplete="email" required class="mt-1 block w-full rounded border px-3 py-2" />
                <small v-if="form.errors.email" class="text-red-600">{{ form.errors.email }}</small>
            </label>

            <label class="block">
                <span class="text-sm">Senha</span>
                <input v-model="form.password" type="password" autocomplete="new-password" required class="mt-1 block w-full rounded border px-3 py-2" />
                <small v-if="form.errors.password" class="text-red-600">{{ form.errors.password }}</small>
            </label>

            <label class="block">
                <span class="text-sm">Repita a senha</span>
                <input v-model="form.password_confirmation" type="password" autocomplete="new-password" required class="mt-1 block w-full rounded border px-3 py-2" />
                <small v-if="form.errors.password_confirmation" class="text-red-600">{{ form.errors.password_confirmation }}</small>
            </label>

            <button type="submit" class="w-full rounded bg-black px-3 py-2 text-white" :disabled="form.processing">Criar conta</button>
        </form>

        <p class="mt-6 text-sm">
            Já tem conta? <Link :href="to('login')" class="underline">Entrar</Link>
        </p>
    </main>
</template>

VUE,
            default => $this->react_register(),
        };
    }

    private function react_login(): string
    {
        return <<<JSX
import { Head, Link, useForm, usePage } from '@inertiajs/react'
import { to } from '@mucrm/url'
import AppLayout from '@/layouts/AppLayout'

export default function Login() {
    const { flash } = usePage()
    const form = useForm({ email: '', password: '', remember: false })

    function submit(event) {
        event.preventDefault()
        form.post(to('login.store'), { onFinish: () => form.reset('password') })
    }

    return (
        <>
            <Head title="Entrar" />

            <main className="mx-auto w-full max-w-sm py-12">
                <h1 className="mb-6 text-2xl font-bold">Entrar</h1>

                {flash?.success && <p className="mb-4 text-sm text-green-600">{flash.success}</p>}

                <form className="space-y-4" onSubmit={submit}>
                    <label className="block">
                        <span className="text-sm">E-mail</span>
                        <input type="email" autoComplete="email" required value={form.data.email} onChange={(e) => form.setData('email', e.target.value)} className="mt-1 block w-full rounded border px-3 py-2" />
                        {form.errors.email && <small className="text-red-600">{form.errors.email}</small>}
                    </label>

                    <label className="block">
                        <span className="text-sm">Senha</span>
                        <input type="password" autoComplete="current-password" required value={form.data.password} onChange={(e) => form.setData('password', e.target.value)} className="mt-1 block w-full rounded border px-3 py-2" />
                        {form.errors.password && <small className="text-red-600">{form.errors.password}</small>}
                    </label>

                    <label className="flex items-center gap-2 text-sm">
                        <input type="checkbox" checked={form.data.remember} onChange={(e) => form.setData('remember', e.target.checked)} />
                        Manter conectado
                    </label>

                    <button type="submit" className="w-full rounded bg-black px-3 py-2 text-white" disabled={form.processing}>Entrar</button>
                </form>

                <p className="mt-6 text-sm">
                    <Link href={to('password.request')} className="underline">Esqueci a senha</Link>
                </p>
                <p className="mt-2 text-sm">
                    Não tem conta? <Link href={to('register')} className="underline">Criar conta</Link>
                </p>
            </main>
        </>
    )
}

Login.layout = (page) => <AppLayout>{page}</AppLayout>

JSX;
    }

    private function react_register(): string
    {
        return <<<JSX
import { Head, Link, useForm } from '@inertiajs/react'
import { to } from '@mucrm/url'
import AppLayout from '@/layouts/AppLayout'

export default function Register() {
    const form = useForm({ name: '', email: '', password: '', password_confirmation: '' })

    function submit(event) {
        event.preventDefault()
        form.post(to('register.store'), { onFinish: () => form.reset('password', 'password_confirmation') })
    }

    const field = (name, label, type, autoComplete) => (
        <label className="block">
            <span className="text-sm">{label}</span>
            <input type={type} autoComplete={autoComplete} required value={form.data[name]} onChange={(e) => form.setData(name, e.target.value)} className="mt-1 block w-full rounded border px-3 py-2" />
            {form.errors[name] && <small className="text-red-600">{form.errors[name]}</small>}
        </label>
    )

    return (
        <>
            <Head title="Criar conta" />

            <main className="mx-auto w-full max-w-sm py-12">
                <h1 className="mb-6 text-2xl font-bold">Criar conta</h1>

                <form className="space-y-4" onSubmit={submit}>
                    {field('name', 'Nome', 'text', 'name')}
                    {field('email', 'E-mail', 'email', 'email')}
                    {field('password', 'Senha', 'password', 'new-password')}
                    {field('password_confirmation', 'Repita a senha', 'password', 'new-password')}

                    <button type="submit" className="w-full rounded bg-black px-3 py-2 text-white" disabled={form.processing}>Criar conta</button>
                </form>

                <p className="mt-6 text-sm">
                    Já tem conta? <Link href={to('login')} className="underline">Entrar</Link>
                </p>
            </main>
        </>
    )
}

Register.layout = (page) => <AppLayout>{page}</AppLayout>

JSX;
    }


    private function usage(output $out): void
    {
        $out->error('Uso:');
        $out->error('  php mucrm make:auth');
    }
}
