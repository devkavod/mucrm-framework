<?php

namespace MUCRM\engine\console;

use MUCRM\engine\core\kernel;
use MUCRM\engine\support\stack;

/**
 * make:auth — login, cadastro e sair, prontos para editar, na stack do projeto.
 *
 *   php mucrm make:auth
 *
 * Cria:
 *   app/http/web/handlers/auth_handler.php     login, cadastro e sair
 *   app/http/data/login_data.php               regras do login
 *   app/http/data/register_data.php            regras do cadastro
 *   themes/{tema}/auth/login.mucrm.php         (stack php)  ou  pages/auth/Login.vue / .jsx
 *   themes/{tema}/auth/register.mucrm.php      (stack php)  ou  pages/auth/Register.vue / .jsx
 * e acrescenta as rotas /entrar, /cadastro e /sair no routes/web.php.
 *
 * Usa a tabela users e o model app/shared/models/user.php que já vêm no projeto. O login
 * tem limite de 5 tentativas por minuto (por e-mail e IP). Recuperar senha fica de fora:
 * depende do e-mail configurado e de como cada projeto quer o fluxo.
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
            $login    = generator::page('auth/Login', null, $stack);
            $register = generator::page('auth/Register', null, $stack);
            $handler  = kernel::base_path('app/http/web/handlers/auth_handler.php');
            $loginData    = generator::place('data', 'login_data');
            $registerData = generator::place('data', 'register_data');

            scaffolding::write_files([
                $handler                  => $this->handler_stub($stack, $login['name'], $register['name']),
                $loginData['path']        => $this->login_data_stub($loginData['namespace']),
                $registerData['path']     => $this->register_data_stub($registerData['namespace']),
                $login['path']            => $this->login_page($stack),
                $register['path']         => $this->register_page($stack),
            ], array_values(array_filter([$login['legacy'] ?? null, $register['legacy'] ?? null])));

            $out->line('Handler criado: ' . scaffolding::relative($handler));
            $out->line('Data criado:    ' . scaffolding::relative($loginData['path']));
            $out->line('Data criado:    ' . scaffolding::relative($registerData['path']));
            $out->line(($stack === stack::PHP ? 'View criada:    ' : 'Página criada:  ') . scaffolding::relative($login['path']));
            $out->line(($stack === stack::PHP ? 'View criada:    ' : 'Página criada:  ') . scaffolding::relative($register['path']));

            $this->add_routes($out);

            $out->line();
            $out->line("Pronto: /entrar, /cadastro e /sair. Proteja rotas com o middleware 'auth:user'.");

            return 0;
        } catch (\Throwable $e) {
            return scaffolding::fail($out, $e, $this->usage(...));
        }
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
        $use = 'use MUCRM\\http\\web\\handlers\\auth_handler;';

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
        $out->line('Rotas:          routes/web.php (/entrar, /cadastro, /sair)');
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

        res()->success('Conta criada. Bem-vindo, ' . \$user->name . '!')->to('home');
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
 */
class register_data extends data
{
    public function rules(): array
    {
        return [
            'name'                  => 'required|max:80',
            'email'                 => 'required|email|max:255|unique:users,email',
            'password'              => 'required|min:8|max:255',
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
            'password.min'                => 'A senha precisa de pelo menos 8 caracteres.',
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

<main style="width: 100%; max-width: 380px;">
    <h1 style="margin: 0 0 24px; color: #f8fafc;">Entrar</h1>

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
import { Head, Link, useForm } from '@inertiajs/react'
import { to } from '@mucrm/url'
import AppLayout from '@/layouts/AppLayout'

export default function Login() {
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
