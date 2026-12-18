<?php

namespace MUCRM\engine\console;

use MUCRM\engine\core\kernel;
use MUCRM\engine\support\stack;

/**
 * make:auth — login, register, logout, "forgot password" and email confirmation, ready
 * to edit, on the project's stack.
 *
 *   php mucrm make:auth
 *
 * Creates:
 *   app/http/web/handlers/auth_handler.php          login, register and logout
 *   app/http/web/handlers/password_handler.php      forgot password / new password
 *   app/http/web/handlers/verification_handler.php  confirm your email
 *   app/http/data/*_data.php                        form rules
 *   app/shared/mailers/*_mail.php                   password-link and confirmation emails
 *   themes/{theme}/emails/auth/*.mucrm.php          email bodies
 *   themes/{theme}/auth/*.mucrm.php                 (php stack)  or  pages/auth/*.vue / .jsx
 *   database/migrations/..._create_password_reset_tokens_table.php
 *   database/migrations/..._add_email_verified_at_to_users_table.php
 *   database/migrations/..._create_remember_tokens_table.php
 * and adds the routes to routes/web.php.
 *
 * Uses the users table and the app/shared/models/user.php model that already ship with the project. Login
 * is limited to 5 attempts per minute (by email and IP); the password-link request, 5
 * per minute per IP, always with the same answer (it does not reveal who has an account). The emails
 * go through the queue (php mucrm jobs:work).
 *
 * If any file already exists, nothing is created.
 */
final class make_auth_command
{
    /**
     * @param list<string> $argv CLI-style arguments: [0 => 'mucrm', 1 => command, 2.. => arguments].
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

            // Migrations: only the ones the project does not have yet (a matching name is enough).
            $migrations = [
                'create_password_reset_tokens_table'   => make_auth_stubs::password_tokens_migration(),
                'add_email_verified_at_to_users_table' => make_auth_stubs::email_verified_migration(),
                'create_remember_tokens_table'         => make_auth_stubs::remember_tokens_migration(),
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
                $out->line('Created: ' . scaffolding::relative($path));
            }

            $this->add_routes($out);

            $out->line();
            $out->line('Ready: /login, /register, /logout, /forgot-password and /email/verify.');
            $out->line('Run php mucrm migrate and keep php mucrm jobs:work running (the emails go through the queue).');
            $out->line("Protect routes with the 'auth:user' middleware and, to require a confirmed email, 'verified'.");

            return 0;
        } catch (\Throwable $e) {
            return scaffolding::fail($out, $e, $this->usage(...));
        }
    }

    /**
     * Path of a new migration in database/migrations, or null if the project already has
     * one with the same name (from another date). $offset separates the timestamps of two migrations
     * created in the same second, so the order stays right.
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
     * Appends the routes at the end of routes/web.php (once only).
     */
    private function add_routes(output $out): void
    {
        $file = kernel::base_path('routes/web.php');

        if (!is_file($file)) {
            $out->line('');
            $out->line('No routes/web.php: add the routes below wherever you prefer.');
            $out->line($this->routes());

            return;
        }

        $contents = (string) file_get_contents($file);

        if (str_contains($contents, 'auth_handler')) {
            $out->line('Routes: routes/web.php already uses auth_handler (nothing changed).');

            return;
        }

        $eol = str_contains($contents, "\r\n") ? "\r\n" : "\n";
        $use = implode($eol, [
            'use MUCRM\\http\\web\\handlers\\auth_handler;',
            'use MUCRM\\http\\web\\handlers\\password_handler;',
            'use MUCRM\\http\\web\\handlers\\verification_handler;',
        ]);

        // The use goes in after the file's last use (or after <?php).
        // The match ends at ';', so the line break (\n or \r\n) stays where it was.
        if (preg_match_all('/^use [^;\r\n]+;/m', $contents, $matches, PREG_OFFSET_CAPTURE)) {
            $last     = end($matches[0]);
            $position = $last[1] + strlen($last[0]);
            $contents = substr($contents, 0, $position) . $eol . $use . substr($contents, $position);
        } else {
            $contents = preg_replace('/^<\?php\s*/', '<?php' . $eol . $eol . $use . $eol . $eol, $contents, 1);
        }

        // The routes are normalized to \n before using the file's line break: in a checkout
        // with CRLF the text itself would already have \r\n and would become \r\r\n.
        $routes   = str_replace("\r\n", "\n", $this->routes());
        $contents = rtrim($contents) . $eol . $eol . str_replace("\n", $eol, $routes) . $eol;

        file_put_contents($file, $contents);
        $out->line('Routes: routes/web.php (/login, /register, /logout, /forgot-password, /reset-password, /email/verify)');
    }

    private function routes(): string
    {
        return <<<'PHP'
// Login, register and logout (php mucrm make:auth)
uri::get('/login', [auth_handler::class, 'login'])->name('login');
uri::post('/login', [auth_handler::class, 'authenticate'])->name('login.store');
uri::get('/register', [auth_handler::class, 'register'])->name('register');
uri::post('/register', [auth_handler::class, 'store'])->name('register.store');
uri::post('/logout', [auth_handler::class, 'logout'])->name('logout');

// Forgot password: a one-time email link that expires
uri::get('/forgot-password', [password_handler::class, 'forgot'])->name('password.request');
uri::post('/forgot-password', [password_handler::class, 'send'])->name('password.email');
uri::get('/reset-password/{token}', [password_handler::class, 'edit'])->name('password.reset');
uri::post('/reset-password', [password_handler::class, 'update'])->name('password.update');

// Email confirmation (routes that require it: middleware 'verified')
uri::get('/email/verify', [verification_handler::class, 'notice'])->name('verification.notice')->middleware('auth:user');
uri::get('/email/verify/{id:int}/{hash}', [verification_handler::class, 'verify'])->name('verification.verify')->middleware('signed');
uri::post('/email/resend', [verification_handler::class, 'resend'])->name('verification.send')->middleware('auth:user');
PHP;
    }

    private function handler_stub(string $stack, string $loginPage, string $registerPage): string
    {
        $showLogin = $stack === stack::PHP
            ? "return \$this->view('{$loginPage}')->title('Sign in');"
            : "return inertia('{$loginPage}');";

        $showRegister = $stack === stack::PHP
            ? "return \$this->view('{$registerPage}')->title('Create account');"
            : "return inertia('{$registerPage}');";

        return <<<PHP
<?php

/**
 * Generated by the MUCRM Framework (php mucrm make:auth).
 * Questions: https://mucrm.com.br/docs
 */

namespace MUCRM\\http\\web\\handlers;

use MUCRM\\engine\\support\\auth\\auth;
use MUCRM\\engine\\support\\{hash, rate_limiter};
use MUCRM\\http\\data\\{login_data, register_data};
use MUCRM\\http\\handler;
use MUCRM\\shared\\models\\user;

/**
 * Login, register and logout (the 'user' guard).
 */
class auth_handler extends handler
{
    /** How many failed login attempts per minute, by email and IP. */
    private const MAX_ATTEMPTS = 5;

    /** GET /login */
    public function login()
    {
        if (auth::check('user')) {
            res()->to('home');
        }

        {$showLogin}
    }

    /** POST /login */
    public function authenticate()
    {
        \$data    = login_data::validate();
        \$limiter = new rate_limiter();
        \$key     = 'login:' . mb_strtolower(trim(\$data['email'])) . '|' . request()->ip();

        if (\$limiter->too_many_attempts(\$key, self::MAX_ATTEMPTS)) {
            \$seconds = \$limiter->available_in(\$key);
            res()->with_input('email', "Too many attempts. Try again in {\$seconds} seconds.")->back();
        }

        if (!auth::attempt(['email' => \$data['email'], 'password' => \$data['password']], (bool) request('remember'))) {
            \$limiter->hit(\$key, 60);
            res()->with_input('email', 'Email or password is incorrect.')->back();
        }

        \$limiter->clear(\$key);

        res()->success('Welcome, ' . auth('user')->name . '!')->to('home');
    }

    /** GET /register */
    public function register()
    {
        if (auth::check('user')) {
            res()->to('home');
        }

        {$showRegister}
    }

    /** POST /register */
    public function store()
    {
        \$data = register_data::validate();

        \$user = user::create([
            'name'     => trim(\$data['name']),
            'email'    => mb_strtolower(trim(\$data['email'])),
            'password' => hash::make(\$data['password']),
        ]);

        auth::login(\$user, 'user');

        // Email confirmation link (goes through the queue).
        verification_handler::send_link(\$user);

        res()->success('Account created. We sent a link to confirm your email.')->to('home');
    }

    /** POST /logout */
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
 * Generated by the MUCRM Framework (php mucrm make:auth).
 */

namespace {$namespace};

use MUCRM\\engine\\http\\data;

/**
 * Login form. In the handler: \$data = login_data::validate();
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
            'email.required'    => 'Enter your email.',
            'email.email'       => 'This email does not look valid.',
            'password.required' => 'Enter your password.',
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
 * Generated by the MUCRM Framework (php mucrm make:auth).
 */

namespace {$namespace};

use MUCRM\\engine\\http\\data;

/**
 * Registration form. In the handler: \$data = register_data::validate();
 *
 * The 'password' rule follows config auth.password (minimum length, numbers, symbols...).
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
            'name.required'               => 'Enter your name.',
            'email.required'              => 'Enter your email.',
            'email.email'                 => 'This email does not look valid.',
            'email.unique'                => 'An account with this email already exists.',
            'password.required'           => 'Create a password.',
            'password_confirmation.match' => 'The passwords do not match.',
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
    <h1 style="margin: 0 0 24px; color: #f8fafc;">Sign in</h1>

    <?php if ($flash): ?>
        <p style="color: <?= $flash['type'] === 'success' ? '#4ade80' : '#f87171' ?>;"><?= e($flash['message']) ?></p>
    <?php endif; ?>

    <form method="post" action="<?= e(to('login.store')) ?>">
        <?= csrf() ?>

        <label style="display: block; margin-bottom: 16px;">
            Email
            <input type="email" name="email" value="<?= e(old('email')) ?>" autocomplete="email" required style="display: block; width: 100%; padding: 8px;" />
            <small style="color: #f87171;"><?= e(error('email')) ?></small>
        </label>

        <label style="display: block; margin-bottom: 16px;">
            Password
            <input type="password" name="password" autocomplete="current-password" required style="display: block; width: 100%; padding: 8px;" />
            <small style="color: #f87171;"><?= e(error('password')) ?></small>
        </label>

        <label style="display: block; margin-bottom: 24px;">
            <input type="checkbox" name="remember" value="1" /> Stay signed in
        </label>

        <button type="submit" style="width: 100%; padding: 10px;">Sign in</button>
    </form>

    <p><a href="<?= e(to('password.request')) ?>">Forgot password</a></p>
    <p>No account? <a href="<?= e(to('register')) ?>">Create account</a></p>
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
    <Head title="Sign in" />

    <main class="mx-auto w-full max-w-sm py-12">
        <h1 class="mb-6 text-2xl font-bold">Sign in</h1>

        <p v-if="$page.flash?.success" class="mb-4 text-sm text-green-600">{{ $page.flash.success }}</p>

        <form class="space-y-4" @submit.prevent="submit">
            <label class="block">
                <span class="text-sm">Email</span>
                <input v-model="form.email" type="email" autocomplete="email" required class="mt-1 block w-full rounded border px-3 py-2" />
                <small v-if="form.errors.email" class="text-red-600">{{ form.errors.email }}</small>
            </label>

            <label class="block">
                <span class="text-sm">Password</span>
                <input v-model="form.password" type="password" autocomplete="current-password" required class="mt-1 block w-full rounded border px-3 py-2" />
                <small v-if="form.errors.password" class="text-red-600">{{ form.errors.password }}</small>
            </label>

            <label class="flex items-center gap-2 text-sm">
                <input v-model="form.remember" type="checkbox" />
                Stay signed in
            </label>

            <button type="submit" class="w-full rounded bg-black px-3 py-2 text-white" :disabled="form.processing">Sign in</button>
        </form>

        <p class="mt-6 text-sm">
            <Link :href="to('password.request')" class="underline">Forgot password</Link>
        </p>
        <p class="mt-2 text-sm">
            No account? <Link :href="to('register')" class="underline">Create account</Link>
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
    <h1 style="margin: 0 0 24px; color: #f8fafc;">Create account</h1>

    <form method="post" action="<?= e(to('register.store')) ?>">
        <?= csrf() ?>

        <label style="display: block; margin-bottom: 16px;">
            Name
            <input type="text" name="name" value="<?= e(old('name')) ?>" autocomplete="name" required style="display: block; width: 100%; padding: 8px;" />
            <small style="color: #f87171;"><?= e(error('name')) ?></small>
        </label>

        <label style="display: block; margin-bottom: 16px;">
            Email
            <input type="email" name="email" value="<?= e(old('email')) ?>" autocomplete="email" required style="display: block; width: 100%; padding: 8px;" />
            <small style="color: #f87171;"><?= e(error('email')) ?></small>
        </label>

        <label style="display: block; margin-bottom: 16px;">
            Password
            <input type="password" name="password" autocomplete="new-password" required style="display: block; width: 100%; padding: 8px;" />
            <small style="color: #f87171;"><?= e(error('password')) ?></small>
        </label>

        <label style="display: block; margin-bottom: 24px;">
            Repeat the password
            <input type="password" name="password_confirmation" autocomplete="new-password" required style="display: block; width: 100%; padding: 8px;" />
            <small style="color: #f87171;"><?= e(error('password_confirmation')) ?></small>
        </label>

        <button type="submit" style="width: 100%; padding: 10px;">Create account</button>
    </form>

    <p>Already have an account? <a href="<?= e(to('login')) ?>">Sign in</a></p>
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
    <Head title="Create account" />

    <main class="mx-auto w-full max-w-sm py-12">
        <h1 class="mb-6 text-2xl font-bold">Create account</h1>

        <form class="space-y-4" @submit.prevent="submit">
            <label class="block">
                <span class="text-sm">Name</span>
                <input v-model="form.name" type="text" autocomplete="name" required class="mt-1 block w-full rounded border px-3 py-2" />
                <small v-if="form.errors.name" class="text-red-600">{{ form.errors.name }}</small>
            </label>

            <label class="block">
                <span class="text-sm">Email</span>
                <input v-model="form.email" type="email" autocomplete="email" required class="mt-1 block w-full rounded border px-3 py-2" />
                <small v-if="form.errors.email" class="text-red-600">{{ form.errors.email }}</small>
            </label>

            <label class="block">
                <span class="text-sm">Password</span>
                <input v-model="form.password" type="password" autocomplete="new-password" required class="mt-1 block w-full rounded border px-3 py-2" />
                <small v-if="form.errors.password" class="text-red-600">{{ form.errors.password }}</small>
            </label>

            <label class="block">
                <span class="text-sm">Repeat the password</span>
                <input v-model="form.password_confirmation" type="password" autocomplete="new-password" required class="mt-1 block w-full rounded border px-3 py-2" />
                <small v-if="form.errors.password_confirmation" class="text-red-600">{{ form.errors.password_confirmation }}</small>
            </label>

            <button type="submit" class="w-full rounded bg-black px-3 py-2 text-white" :disabled="form.processing">Create account</button>
        </form>

        <p class="mt-6 text-sm">
            Already have an account? <Link :href="to('login')" class="underline">Sign in</Link>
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
            <Head title="Sign in" />

            <main className="mx-auto w-full max-w-sm py-12">
                <h1 className="mb-6 text-2xl font-bold">Sign in</h1>

                {flash?.success && <p className="mb-4 text-sm text-green-600">{flash.success}</p>}

                <form className="space-y-4" onSubmit={submit}>
                    <label className="block">
                        <span className="text-sm">Email</span>
                        <input type="email" autoComplete="email" required value={form.data.email} onChange={(e) => form.setData('email', e.target.value)} className="mt-1 block w-full rounded border px-3 py-2" />
                        {form.errors.email && <small className="text-red-600">{form.errors.email}</small>}
                    </label>

                    <label className="block">
                        <span className="text-sm">Password</span>
                        <input type="password" autoComplete="current-password" required value={form.data.password} onChange={(e) => form.setData('password', e.target.value)} className="mt-1 block w-full rounded border px-3 py-2" />
                        {form.errors.password && <small className="text-red-600">{form.errors.password}</small>}
                    </label>

                    <label className="flex items-center gap-2 text-sm">
                        <input type="checkbox" checked={form.data.remember} onChange={(e) => form.setData('remember', e.target.checked)} />
                        Stay signed in
                    </label>

                    <button type="submit" className="w-full rounded bg-black px-3 py-2 text-white" disabled={form.processing}>Sign in</button>
                </form>

                <p className="mt-6 text-sm">
                    <Link href={to('password.request')} className="underline">Forgot password</Link>
                </p>
                <p className="mt-2 text-sm">
                    No account? <Link href={to('register')} className="underline">Create account</Link>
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
            <Head title="Create account" />

            <main className="mx-auto w-full max-w-sm py-12">
                <h1 className="mb-6 text-2xl font-bold">Create account</h1>

                <form className="space-y-4" onSubmit={submit}>
                    {field('name', 'Name', 'text', 'name')}
                    {field('email', 'Email', 'email', 'email')}
                    {field('password', 'Password', 'password', 'new-password')}
                    {field('password_confirmation', 'Repeat the password', 'password', 'new-password')}

                    <button type="submit" className="w-full rounded bg-black px-3 py-2 text-white" disabled={form.processing}>Create account</button>
                </form>

                <p className="mt-6 text-sm">
                    Already have an account? <Link href={to('login')} className="underline">Sign in</Link>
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
        $out->error('Usage:');
        $out->error('  php mucrm make:auth');
    }
}
