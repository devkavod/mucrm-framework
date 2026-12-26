<?php

namespace MUCRM\engine\console;

use MUCRM\engine\core\kernel;
use MUCRM\engine\database\migrations\migration_creator;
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
     * Runs the command and returns the exit code: 0 when all went well.
     *
     * @param list<string> $argv CLI-style arguments: [0 => 'mucrm', 1 => command, 2.. => arguments].
     */
    public function handle(array $argv, output $out): int
    {
        try {
            scaffolding::parse_argv($argv, [], 0);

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

            // Create only the migrations the project does not have yet (comparing the name, not the date).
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

            // .tsx pages need a type in the layout parameter.
            foreach ($pages as $page) {
                if (str_ends_with($page['path'], '.tsx')) {
                    $files[$page['path']] = generator::type_layout($files[$page['path']]);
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
     * Returns the path of a new migration in database/migrations, or null if the project already has
     * one with the same name (from another date). $offset is added to the seconds, so migrations
     * created together run in the right order.
     */
    private function migration_path(string $slug, int $offset): ?string
    {
        $dir = kernel::base_path('database/migrations');

        if (glob($dir . '/*_' . $slug . '.php') !== []) {
            return null;
        }

        return $dir . '/' . migration_creator::timestamp($offset) . '_' . $slug . '.php';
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

        // Put the new "use" lines after the last one in the file (or after <?php). The search ends at
        // ';', so the line break stays where it was.
        if (preg_match_all('/^use [^;\r\n]+;/m', $contents, $matches, PREG_OFFSET_CAPTURE)) {
            $last     = end($matches[0]);
            $position = $last[1] + strlen($last[0]);
            $contents = substr($contents, 0, $position) . $eol . $use . substr($contents, $position);
        } else {
            $contents = preg_replace('/^<\?php\s*/', '<?php' . $eol . $eol . $use . $eol . $eol, $contents, 1);
        }

        // Use only \n first and then the line break of the file. Otherwise a text that already had
        // \r\n would get \r\r\n.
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
            ? "return \$this->view('{$loginPage}')->title(__('auth.sign_in'));"
            : "return inertia('{$loginPage}');";

        $showRegister = $stack === stack::PHP
            ? "return \$this->view('{$registerPage}')->title(__('auth.create_account'));"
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

        // Count before checking the password, so many requests sent at the same moment do not get extra guesses.
        if (!\$limiter->attempt(\$key, self::MAX_ATTEMPTS, 60)) {
            \$seconds = \$limiter->available_in(\$key);
            res()->with_input('email', __('auth.throttle', ['seconds' => \$seconds]))->back();
        }

        if (!auth::attempt(['email' => \$data['email'], 'password' => \$data['password']], (bool) request('remember'))) {
            res()->with_input('email', __('auth.failed'))->back();
        }

        \$limiter->clear(\$key);

        res()->success(__('auth.welcome', ['name' => auth('user')->name]))->to('home');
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

        res()->success(__('auth.account_created'))->to('home');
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
            'email.required'    => __('auth.email_required'),
            'email.email'       => __('auth.email_invalid'),
            'password.required' => __('auth.password_required'),
        ];
    }

    /** Field names inside the messages. */
    public function attributes(): array
    {
        return [
            'email'    => __('auth.attributes.email'),
            'password' => __('auth.attributes.password'),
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
            'name.required'               => __('auth.name_required'),
            'email.required'              => __('auth.email_required'),
            'email.email'                 => __('auth.email_invalid'),
            'email.unique'                => __('auth.email_taken'),
            'password.required'           => __('auth.password_create'),
            'password_confirmation.match' => __('auth.password_mismatch'),
        ];
    }

    /** Field names inside the messages. */
    public function attributes(): array
    {
        return [
            'name'                  => __('auth.attributes.name'),
            'email'                 => __('auth.attributes.email'),
            'password'              => __('auth.attributes.password'),
            'password_confirmation' => __('auth.attributes.password_confirmation'),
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
    <h1 style="margin: 0 0 24px; color: #f8fafc;"><?= e(__('auth.sign_in')) ?></h1>

    <?php if ($flash): ?>
        <p style="color: <?= $flash['type'] === 'success' ? '#4ade80' : '#f87171' ?>;"><?= e($flash['message']) ?></p>
    <?php endif; ?>

    <form method="post" action="<?= e(to('login.store')) ?>">
        <?= csrf() ?>

        <label style="display: block; margin-bottom: 16px;">
            <?= e(__('auth.labels.email')) ?>
            <input type="email" name="email" value="<?= e(old('email')) ?>" autocomplete="email" required style="display: block; width: 100%; padding: 8px;" />
            <small style="color: #f87171;"><?= e(error('email')) ?></small>
        </label>

        <label style="display: block; margin-bottom: 16px;">
            <?= e(__('auth.labels.password')) ?>
            <input type="password" name="password" autocomplete="current-password" required style="display: block; width: 100%; padding: 8px;" />
            <small style="color: #f87171;"><?= e(error('password')) ?></small>
        </label>

        <label style="display: block; margin-bottom: 24px;">
            <input type="checkbox" name="remember" value="1" /> <?= e(__('auth.stay_signed_in')) ?>
        </label>

        <button type="submit" style="width: 100%; padding: 10px;"><?= e(__('auth.sign_in')) ?></button>
    </form>

    <p><a href="<?= e(to('password.request')) ?>"><?= e(__('auth.forgot_password')) ?></a></p>
    <p><?= e(__('auth.no_account')) ?> <a href="<?= e(to('register')) ?>"><?= e(__('auth.create_account')) ?></a></p>
</main>

PHP,
            stack::VUE => <<<'VUE'
<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3'
import { t } from '@mucrm/lang.js'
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
    <Head :title="t('auth.sign_in')" />

    <div class="mx-auto w-full max-w-sm py-12">
        <h1 class="mb-6 text-2xl font-bold">{{ t('auth.sign_in') }}</h1>

        <p v-if="$page.flash?.success" class="mb-4 text-sm text-green-600">{{ $page.flash.success }}</p>

        <form class="space-y-4" @submit.prevent="submit">
            <label class="block">
                <span class="text-sm">{{ t('auth.labels.email') }}</span>
                <input v-model="form.email" type="email" autocomplete="email" required class="mt-1 block w-full rounded border px-3 py-2" />
                <small v-if="form.errors.email" class="text-red-600">{{ form.errors.email }}</small>
            </label>

            <label class="block">
                <span class="text-sm">{{ t('auth.labels.password') }}</span>
                <input v-model="form.password" type="password" autocomplete="current-password" required class="mt-1 block w-full rounded border px-3 py-2" />
                <small v-if="form.errors.password" class="text-red-600">{{ form.errors.password }}</small>
            </label>

            <label class="flex items-center gap-2 text-sm">
                <input v-model="form.remember" type="checkbox" />
                {{ t('auth.stay_signed_in') }}
            </label>

            <button type="submit" class="w-full rounded bg-blue-600 hover:bg-blue-500 px-3 py-2 text-white" :disabled="form.processing">{{ t('auth.sign_in') }}</button>
        </form>

        <p class="mt-6 text-sm">
            <Link :href="to('password.request')" class="underline">{{ t('auth.forgot_password') }}</Link>
        </p>
        <p class="mt-2 text-sm">
            {{ t('auth.no_account') }} <Link :href="to('register')" class="underline">{{ t('auth.create_account') }}</Link>
        </p>
    </div>
</template>

VUE,
            default => $this->react_login(),
        };
    }

    private function register_page(string $stack): string
    {
        return match ($stack) {
            stack::PHP => <<<'PHP'
<?php // Register. Handler: app/http/web/handlers/auth_handler.php ?>

<main style="width: 100%; max-width: 380px;">
    <h1 style="margin: 0 0 24px; color: #f8fafc;"><?= e(__('auth.create_account')) ?></h1>

    <form method="post" action="<?= e(to('register.store')) ?>">
        <?= csrf() ?>

        <label style="display: block; margin-bottom: 16px;">
            <?= e(__('auth.labels.name')) ?>
            <input type="text" name="name" value="<?= e(old('name')) ?>" autocomplete="name" required style="display: block; width: 100%; padding: 8px;" />
            <small style="color: #f87171;"><?= e(error('name')) ?></small>
        </label>

        <label style="display: block; margin-bottom: 16px;">
            <?= e(__('auth.labels.email')) ?>
            <input type="email" name="email" value="<?= e(old('email')) ?>" autocomplete="email" required style="display: block; width: 100%; padding: 8px;" />
            <small style="color: #f87171;"><?= e(error('email')) ?></small>
        </label>

        <label style="display: block; margin-bottom: 16px;">
            <?= e(__('auth.labels.password')) ?>
            <input type="password" name="password" autocomplete="new-password" required style="display: block; width: 100%; padding: 8px;" />
            <small style="color: #f87171;"><?= e(error('password')) ?></small>
        </label>

        <label style="display: block; margin-bottom: 24px;">
            <?= e(__('auth.labels.password_confirmation')) ?>
            <input type="password" name="password_confirmation" autocomplete="new-password" required style="display: block; width: 100%; padding: 8px;" />
            <small style="color: #f87171;"><?= e(error('password_confirmation')) ?></small>
        </label>

        <button type="submit" style="width: 100%; padding: 10px;"><?= e(__('auth.create_account')) ?></button>
    </form>

    <p><?= e(__('auth.have_account')) ?> <a href="<?= e(to('login')) ?>"><?= e(__('auth.sign_in')) ?></a></p>
</main>

PHP,
            stack::VUE => <<<'VUE'
<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3'
import { t } from '@mucrm/lang.js'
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
    <Head :title="t('auth.create_account')" />

    <div class="mx-auto w-full max-w-sm py-12">
        <h1 class="mb-6 text-2xl font-bold">{{ t('auth.create_account') }}</h1>

        <form class="space-y-4" @submit.prevent="submit">
            <label class="block">
                <span class="text-sm">{{ t('auth.labels.name') }}</span>
                <input v-model="form.name" type="text" autocomplete="name" required class="mt-1 block w-full rounded border px-3 py-2" />
                <small v-if="form.errors.name" class="text-red-600">{{ form.errors.name }}</small>
            </label>

            <label class="block">
                <span class="text-sm">{{ t('auth.labels.email') }}</span>
                <input v-model="form.email" type="email" autocomplete="email" required class="mt-1 block w-full rounded border px-3 py-2" />
                <small v-if="form.errors.email" class="text-red-600">{{ form.errors.email }}</small>
            </label>

            <label class="block">
                <span class="text-sm">{{ t('auth.labels.password') }}</span>
                <input v-model="form.password" type="password" autocomplete="new-password" required class="mt-1 block w-full rounded border px-3 py-2" />
                <small v-if="form.errors.password" class="text-red-600">{{ form.errors.password }}</small>
            </label>

            <label class="block">
                <span class="text-sm">{{ t('auth.labels.password_confirmation') }}</span>
                <input v-model="form.password_confirmation" type="password" autocomplete="new-password" required class="mt-1 block w-full rounded border px-3 py-2" />
                <small v-if="form.errors.password_confirmation" class="text-red-600">{{ form.errors.password_confirmation }}</small>
            </label>

            <button type="submit" class="w-full rounded bg-blue-600 hover:bg-blue-500 px-3 py-2 text-white" :disabled="form.processing">{{ t('auth.create_account') }}</button>
        </form>

        <p class="mt-6 text-sm">
            {{ t('auth.have_account') }} <Link :href="to('login')" class="underline">{{ t('auth.sign_in') }}</Link>
        </p>
    </div>
</template>

VUE,
            default => $this->react_register(),
        };
    }

    private function react_login(): string
    {
        return <<<JSX
import { Head, Link, useForm, usePage } from '@inertiajs/react'
import { t } from '@mucrm/lang.js'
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
            <Head title={t('auth.sign_in')} />

            <div className="mx-auto w-full max-w-sm py-12">
                <h1 className="mb-6 text-2xl font-bold">{t('auth.sign_in')}</h1>

                {flash?.success && <p className="mb-4 text-sm text-green-600">{flash.success}</p>}

                <form className="space-y-4" onSubmit={submit}>
                    <label className="block">
                        <span className="text-sm">{t('auth.labels.email')}</span>
                        <input type="email" autoComplete="email" required value={form.data.email} onChange={(e) => form.setData('email', e.target.value)} className="mt-1 block w-full rounded border px-3 py-2" />
                        {form.errors.email && <small className="text-red-600">{form.errors.email}</small>}
                    </label>

                    <label className="block">
                        <span className="text-sm">{t('auth.labels.password')}</span>
                        <input type="password" autoComplete="current-password" required value={form.data.password} onChange={(e) => form.setData('password', e.target.value)} className="mt-1 block w-full rounded border px-3 py-2" />
                        {form.errors.password && <small className="text-red-600">{form.errors.password}</small>}
                    </label>

                    <label className="flex items-center gap-2 text-sm">
                        <input type="checkbox" checked={form.data.remember} onChange={(e) => form.setData('remember', e.target.checked)} />
                        {t('auth.stay_signed_in')}
                    </label>

                    <button type="submit" className="w-full rounded bg-blue-600 hover:bg-blue-500 px-3 py-2 text-white" disabled={form.processing}>{t('auth.sign_in')}</button>
                </form>

                <p className="mt-6 text-sm">
                    <Link href={to('password.request')} className="underline">{t('auth.forgot_password')}</Link>
                </p>
                <p className="mt-2 text-sm">
                    {t('auth.no_account')} <Link href={to('register')} className="underline">{t('auth.create_account')}</Link>
                </p>
            </div>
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
import { t } from '@mucrm/lang.js'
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
            <Head title={t('auth.create_account')} />

            <div className="mx-auto w-full max-w-sm py-12">
                <h1 className="mb-6 text-2xl font-bold">{t('auth.create_account')}</h1>

                <form className="space-y-4" onSubmit={submit}>
                    {field('name', t('auth.labels.name'), 'text', 'name')}
                    {field('email', t('auth.labels.email'), 'email', 'email')}
                    {field('password', t('auth.labels.password'), 'password', 'new-password')}
                    {field('password_confirmation', t('auth.labels.password_confirmation'), 'password', 'new-password')}

                    <button type="submit" className="w-full rounded bg-blue-600 hover:bg-blue-500 px-3 py-2 text-white" disabled={form.processing}>{t('auth.create_account')}</button>
                </form>

                <p className="mt-6 text-sm">
                    {t('auth.have_account')} <Link href={to('login')} className="underline">{t('auth.sign_in')}</Link>
                </p>
            </div>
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
