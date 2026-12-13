<?php

namespace MUCRM\engine\console;

use MUCRM\engine\support\stack;

/**
 * Arquivos do make:auth para senha e e-mail: "esqueci a senha", "redefinir senha" e
 * "confirme seu e-mail". Ficam aqui para o make_auth_command só cuidar de onde gravar.
 *
 * Cada método devolve o conteúdo de um arquivo, já pronto para o projeto editar.
 */
final class make_auth_stubs
{
    // ------------------------------------------------------------------
    // Handlers
    // ------------------------------------------------------------------

    /**
     * password_handler: pedir o link (GET/POST /esqueci-a-senha) e trocar a senha
     * (GET /redefinir-senha/{token}, POST /redefinir-senha).
     */
    public static function password_handler(string $stack, string $forgotPage, string $resetPage): string
    {
        $showForgot = $stack === stack::PHP
            ? "return \$this->view('{$forgotPage}')->title('Esqueci a senha');"
            : "return inertia('{$forgotPage}');";

        $showReset = $stack === stack::PHP
            ? "return \$this->view('{$resetPage}', ['token' => \$token, 'email' => (string) request('email')])->title('Nova senha');"
            : "return inertia('{$resetPage}', ['token' => \$token, 'email' => (string) request('email')]);";

        return <<<PHP
<?php

/**
 * Gerado pelo MUCRM Framework (php mucrm make:auth).
 * Em caso de dúvidas, acesse: https://mucrm.com.br/docs
 */

namespace MUCRM\\http\\web\\handlers;

use MUCRM\\engine\\auth\\password_reset;
use MUCRM\\engine\\mail\\mailer;
use MUCRM\\engine\\support\\rate_limiter;
use MUCRM\\http\\data\\{forgot_password_data, reset_password_data};
use MUCRM\\http\\handler;
use MUCRM\\shared\\mailers\\reset_password_mail;

/**
 * Recuperar a senha por e-mail.
 *
 * O link vale uma vez só e por pouco tempo (config auth.passwords.expire, 60 minutos).
 * Trocar a senha derruba as outras sessões da conta no próximo acesso.
 */
class password_handler extends handler
{
    /** Pedidos de link por minuto, por IP. */
    private const MAX_REQUESTS = 5;

    /** GET /esqueci-a-senha */
    public function forgot()
    {
        {$showForgot}
    }

    /** POST /esqueci-a-senha */
    public function send()
    {
        \$data    = forgot_password_data::validate();
        \$limiter = new rate_limiter();
        \$key     = 'password-reset:' . request()->ip();

        if (\$limiter->too_many_attempts(\$key, self::MAX_REQUESTS)) {
            \$seconds = \$limiter->available_in(\$key);
            res()->with_input('email', "Muitos pedidos. Tente de novo em {\$seconds} segundos.")->back();
        }

        \$limiter->hit(\$key, 60);

        // O e-mail vai pela fila (php mucrm jobs:work): a resposta demora o mesmo
        // exista ou não a conta.
        password_reset::send_link(\$data['email'], function (object \$user, string \$token): void {
            \$link = (string) to('password.reset', ['token' => \$token, 'email' => \$user->email]);

            mailer::queue(\$user->email, new reset_password_mail((string) \$user->name, \$link, password_reset::expire_minutes()));
        });

        // A mesma mensagem com ou sem conta: dizer "não existe" revela quem é cliente.
        res()->success('Se houver uma conta com este e-mail, enviamos um link para criar uma senha nova.')->back();
    }

    /** GET /redefinir-senha/{token}?email=... */
    public function edit(string \$token)
    {
        {$showReset}
    }

    /** POST /redefinir-senha */
    public function update()
    {
        \$data   = reset_password_data::validate();
        \$result = password_reset::reset(\$data['email'], \$data['token'], \$data['password']);

        if (\$result !== true) {
            \$message = \$result === 'expired'
                ? 'Este link expirou. Peça um novo em "Esqueci a senha".'
                : 'Este link não vale mais. Peça um novo em "Esqueci a senha".';

            res()->with_input('email', \$message)->back();
        }

        res()->success('Senha alterada. Entre com a senha nova.')->to('login');
    }
}

PHP;
    }

    /**
     * verification_handler: a página "confirme seu e-mail", o link do e-mail e o reenvio.
     */
    public static function verification_handler(string $stack, string $noticePage): string
    {
        $showNotice = $stack === stack::PHP
            ? "return \$this->view('{$noticePage}', ['email' => \$user->email])->title('Confirme seu e-mail');"
            : "return inertia('{$noticePage}', ['email' => \$user->email]);";

        return <<<PHP
<?php

/**
 * Gerado pelo MUCRM Framework (php mucrm make:auth).
 * Em caso de dúvidas, acesse: https://mucrm.com.br/docs
 */

namespace MUCRM\\http\\web\\handlers;

use MUCRM\\engine\\auth\\email_verification;
use MUCRM\\engine\\mail\\mailer;
use MUCRM\\engine\\support\\auth\\auth;
use MUCRM\\engine\\support\\rate_limiter;
use MUCRM\\http\\handler;
use MUCRM\\shared\\mailers\\verify_email_mail;
use MUCRM\\shared\\models\\user;

/**
 * Confirmação do e-mail da conta (coluna users.email_verified_at).
 *
 * Rotas que exigem e-mail confirmado: middleware ['auth:user', 'verified'].
 */
class verification_handler extends handler
{
    /** Reenvios do link por conta, a cada 10 minutos. */
    private const MAX_RESENDS = 3;

    /**
     * Manda o link de confirmação para o usuário (usado no cadastro e no reenvio).
     */
    public static function send_link(object \$user): void
    {
        mailer::queue(\$user->email, new verify_email_mail((string) \$user->name, email_verification::url(\$user)));
    }

    /** GET /email/verificar (com login) */
    public function notice()
    {
        \$user = auth::user('user');

        if (email_verification::is_verified(\$user)) {
            res()->to('home');
        }

        {$showNotice}
    }

    /**
     * GET /email/verificar/{id}/{hash} (link assinado do e-mail; funciona sem login,
     * por exemplo quando a pessoa abre o e-mail no celular).
     */
    public function verify(int \$id, string \$hash)
    {
        \$user = user::find(\$id);

        if (\$user === null || !email_verification::verify(\$user, \$hash)) {
            res()->error('Este link de confirmação não vale mais. Peça um novo.')->to('home');
        }

        res()->success('E-mail confirmado. Obrigado!')->to('home');
    }

    /** POST /email/reenviar (com login) */
    public function resend()
    {
        \$user = auth::user('user');

        if (email_verification::is_verified(\$user)) {
            res()->to('home');
        }

        \$limiter = new rate_limiter();
        \$key     = 'verify-email:' . \$user->id;

        if (\$limiter->too_many_attempts(\$key, self::MAX_RESENDS)) {
            \$minutes = (int) ceil(\$limiter->available_in(\$key) / 60);
            res()->error("Já enviamos alguns links. Tente de novo em {\$minutes} minuto(s).")->back();
        }

        \$limiter->hit(\$key, 600);
        self::send_link(\$user);

        res()->success('Enviamos um novo link para ' . \$user->email . '.')->back();
    }
}

PHP;
    }

    // ------------------------------------------------------------------
    // Data (validação)
    // ------------------------------------------------------------------

    public static function forgot_password_data(string $namespace): string
    {
        return <<<PHP
<?php

/**
 * Gerado pelo MUCRM Framework (php mucrm make:auth).
 */

namespace {$namespace};

use MUCRM\\engine\\http\\data;

/**
 * Formulário "esqueci a senha". No handler: \$data = forgot_password_data::validate();
 */
class forgot_password_data extends data
{
    public function rules(): array
    {
        return [
            'email' => 'required|email|max:255',
        ];
    }

    public function messages(): array
    {
        return [
            'email.required' => 'Informe o e-mail da conta.',
            'email.email'    => 'Este e-mail não parece válido.',
        ];
    }
}

PHP;
    }

    public static function reset_password_data(string $namespace): string
    {
        return <<<PHP
<?php

/**
 * Gerado pelo MUCRM Framework (php mucrm make:auth).
 */

namespace {$namespace};

use MUCRM\\engine\\http\\data;

/**
 * Formulário "nova senha". No handler: \$data = reset_password_data::validate();
 *
 * A regra 'password' segue config auth.password (tamanho mínimo, números, símbolos...).
 */
class reset_password_data extends data
{
    public function rules(): array
    {
        return [
            'token'                 => 'required|max:255',
            'email'                 => 'required|email|max:255',
            'password'              => 'required|password',
            'password_confirmation' => 'required|match:password',
        ];
    }

    public function messages(): array
    {
        return [
            'token.required'              => 'Abra o link que enviamos por e-mail.',
            'email.required'              => 'Informe o e-mail da conta.',
            'email.email'                 => 'Este e-mail não parece válido.',
            'password.required'           => 'Crie uma senha.',
            'password_confirmation.match' => 'As senhas não conferem.',
        ];
    }
}

PHP;
    }

    // ------------------------------------------------------------------
    // E-mails
    // ------------------------------------------------------------------

    public static function reset_password_mail(): string
    {
        return <<<'PHP'
<?php

/**
 * Gerado pelo MUCRM Framework (php mucrm make:auth).
 */

namespace MUCRM\shared\mailers;

use MUCRM\engine\mail\mail;

/**
 * E-mail com o link para criar uma senha nova.
 * View: themes/{tema}/emails/auth/reset_password.mucrm.php
 */
class reset_password_mail extends mail
{
    public function __construct(
        private string $name,
        private string $link,
        private int $minutes,
    ) {
    }

    public function view(): string
    {
        return 'emails.auth.reset_password';
    }

    public function subject(): string
    {
        return 'Criar uma senha nova';
    }

    public function data(): array
    {
        return [
            'name'    => $this->name,
            'link'    => $this->link,
            'minutes' => $this->minutes,
        ];
    }
}

PHP;
    }

    public static function verify_email_mail(): string
    {
        return <<<'PHP'
<?php

/**
 * Gerado pelo MUCRM Framework (php mucrm make:auth).
 */

namespace MUCRM\shared\mailers;

use MUCRM\engine\mail\mail;

/**
 * E-mail com o link que confirma o endereço da conta.
 * View: themes/{tema}/emails/auth/verify_email.mucrm.php
 */
class verify_email_mail extends mail
{
    public function __construct(
        private string $name,
        private string $link,
    ) {
    }

    public function view(): string
    {
        return 'emails.auth.verify_email';
    }

    public function subject(): string
    {
        return 'Confirme seu e-mail';
    }

    public function data(): array
    {
        return [
            'name' => $this->name,
            'link' => $this->link,
        ];
    }
}

PHP;
    }

    public static function reset_password_mail_view(): string
    {
        return <<<'PHP'
<?php // E-mail: app/shared/mailers/reset_password_mail.php ?>
<div style="font-family: Arial, sans-serif; max-width: 520px; margin: 0 auto; color: #1f2937;">
    <p>Olá, <?= e($name) ?>.</p>

    <p>Recebemos um pedido para criar uma senha nova para a sua conta.</p>

    <p style="margin: 24px 0;">
        <a href="<?= e($link) ?>" style="background: #111827; color: #ffffff; padding: 12px 20px; border-radius: 6px; text-decoration: none;">Criar senha nova</a>
    </p>

    <p>O link vale por <?= (int) $minutes ?> minutos e funciona uma vez só.</p>

    <p style="color: #6b7280; font-size: 13px;">Se não foi você, ignore este e-mail: a senha atual continua a mesma.</p>
</div>

PHP;
    }

    public static function verify_email_mail_view(): string
    {
        return <<<'PHP'
<?php // E-mail: app/shared/mailers/verify_email_mail.php ?>
<div style="font-family: Arial, sans-serif; max-width: 520px; margin: 0 auto; color: #1f2937;">
    <p>Olá, <?= e($name) ?>.</p>

    <p>Confirme o seu e-mail para usar todos os recursos da conta.</p>

    <p style="margin: 24px 0;">
        <a href="<?= e($link) ?>" style="background: #111827; color: #ffffff; padding: 12px 20px; border-radius: 6px; text-decoration: none;">Confirmar e-mail</a>
    </p>

    <p style="color: #6b7280; font-size: 13px;">Se você não criou uma conta, ignore este e-mail.</p>
</div>

PHP;
    }

    // ------------------------------------------------------------------
    // Migrations
    // ------------------------------------------------------------------

    public static function password_tokens_migration(): string
    {
        return <<<'PHP'
<?php

use MUCRM\engine\database\migrations\migration;
use MUCRM\engine\schema\blueprint;
use MUCRM\engine\schema\schema;

/**
 * Links de "esqueci a senha" (php mucrm make:auth). Só o hash do token é gravado.
 */
return new class extends migration
{
    public function up(): void
    {
        schema::create_if_not_exists('password_reset_tokens', function (blueprint $table) {
            $table->string('email')->primary();
            $table->string('token', 64);
            $table->timestamp('created_at')->nullable();
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        schema::drop_if_exists('password_reset_tokens');
    }
};

PHP;
    }

    public static function email_verified_migration(): string
    {
        return <<<'PHP'
<?php

use MUCRM\engine\database\migrations\migration;
use MUCRM\engine\schema\blueprint;
use MUCRM\engine\schema\schema;

/**
 * Coluna users.email_verified_at: quando o e-mail foi confirmado (php mucrm make:auth).
 */
return new class extends migration
{
    public function up(): void
    {
        if (schema::has_column('users', 'email_verified_at')) {
            return;
        }

        schema::table('users', function (blueprint $table) {
            $table->timestamp('email_verified_at')->nullable();
        });
    }

    public function down(): void
    {
        if (!schema::has_column('users', 'email_verified_at')) {
            return;
        }

        schema::table('users', function (blueprint $table) {
            $table->drop_column('email_verified_at');
        });
    }
};

PHP;
    }

    // ------------------------------------------------------------------
    // Páginas
    // ------------------------------------------------------------------

    public static function forgot_page(string $stack): string
    {
        return match ($stack) {
            stack::PHP => <<<'PHP'
<?php // Esqueci a senha. Handler: app/http/web/handlers/password_handler.php ?>
<?php $flash = flash_message(); ?>

<main style="width: 100%; max-width: 380px;">
    <h1 style="margin: 0 0 8px; color: #f8fafc;">Esqueci a senha</h1>
    <p style="margin: 0 0 24px;">Informe o e-mail da conta. Enviamos um link para criar uma senha nova.</p>

    <?php if ($flash): ?>
        <p style="color: <?= $flash['type'] === 'success' ? '#4ade80' : '#f87171' ?>;"><?= e($flash['message']) ?></p>
    <?php endif; ?>

    <form method="post" action="<?= e(to('password.email')) ?>">
        <?= csrf() ?>

        <label style="display: block; margin-bottom: 24px;">
            E-mail
            <input type="email" name="email" value="<?= e(old('email')) ?>" autocomplete="email" required style="display: block; width: 100%; padding: 8px;" />
            <small style="color: #f87171;"><?= e(error('email')) ?></small>
        </label>

        <button type="submit" style="width: 100%; padding: 10px;">Enviar link</button>
    </form>

    <p><a href="<?= e(to('login')) ?>">Voltar para o login</a></p>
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
})

function submit() {
    form.post(to('password.email'))
}
</script>

<template>
    <Head title="Esqueci a senha" />

    <main class="mx-auto w-full max-w-sm py-12">
        <h1 class="mb-2 text-2xl font-bold">Esqueci a senha</h1>
        <p class="mb-6 text-sm">Informe o e-mail da conta. Enviamos um link para criar uma senha nova.</p>

        <p v-if="$page.flash?.success" class="mb-4 text-sm text-green-600">{{ $page.flash.success }}</p>

        <form class="space-y-4" @submit.prevent="submit">
            <label class="block">
                <span class="text-sm">E-mail</span>
                <input v-model="form.email" type="email" autocomplete="email" required class="mt-1 block w-full rounded border px-3 py-2" />
                <small v-if="form.errors.email" class="text-red-600">{{ form.errors.email }}</small>
            </label>

            <button type="submit" class="w-full rounded bg-black px-3 py-2 text-white" :disabled="form.processing">Enviar link</button>
        </form>

        <p class="mt-6 text-sm">
            <Link :href="to('login')" class="underline">Voltar para o login</Link>
        </p>
    </main>
</template>

VUE,
            default => <<<'JSX'
import { Head, Link, useForm, usePage } from '@inertiajs/react'
import { to } from '@mucrm/url'
import AppLayout from '@/layouts/AppLayout'

export default function ForgotPassword() {
    const { flash } = usePage()
    const form = useForm({ email: '' })

    function submit(event) {
        event.preventDefault()
        form.post(to('password.email'))
    }

    return (
        <>
            <Head title="Esqueci a senha" />

            <main className="mx-auto w-full max-w-sm py-12">
                <h1 className="mb-2 text-2xl font-bold">Esqueci a senha</h1>
                <p className="mb-6 text-sm">Informe o e-mail da conta. Enviamos um link para criar uma senha nova.</p>

                {flash?.success && <p className="mb-4 text-sm text-green-600">{flash.success}</p>}

                <form className="space-y-4" onSubmit={submit}>
                    <label className="block">
                        <span className="text-sm">E-mail</span>
                        <input type="email" autoComplete="email" required value={form.data.email} onChange={(e) => form.setData('email', e.target.value)} className="mt-1 block w-full rounded border px-3 py-2" />
                        {form.errors.email && <small className="text-red-600">{form.errors.email}</small>}
                    </label>

                    <button type="submit" className="w-full rounded bg-black px-3 py-2 text-white" disabled={form.processing}>Enviar link</button>
                </form>

                <p className="mt-6 text-sm">
                    <Link href={to('login')} className="underline">Voltar para o login</Link>
                </p>
            </main>
        </>
    )
}

ForgotPassword.layout = (page) => <AppLayout>{page}</AppLayout>

JSX,
        };
    }

    public static function reset_page(string $stack): string
    {
        return match ($stack) {
            stack::PHP => <<<'PHP'
<?php // Nova senha. Handler: app/http/web/handlers/password_handler.php ($token e $email vêm do link) ?>

<main style="width: 100%; max-width: 380px;">
    <h1 style="margin: 0 0 24px; color: #f8fafc;">Nova senha</h1>

    <form method="post" action="<?= e(to('password.update')) ?>">
        <?= csrf() ?>
        <input type="hidden" name="token" value="<?= e($token) ?>" />

        <label style="display: block; margin-bottom: 16px;">
            E-mail
            <input type="email" name="email" value="<?= e(old('email') ?: $email) ?>" autocomplete="email" required style="display: block; width: 100%; padding: 8px;" />
            <small style="color: #f87171;"><?= e(error('email')) ?></small>
        </label>

        <label style="display: block; margin-bottom: 16px;">
            Senha nova
            <input type="password" name="password" autocomplete="new-password" required style="display: block; width: 100%; padding: 8px;" />
            <small style="color: #f87171;"><?= e(error('password')) ?></small>
        </label>

        <label style="display: block; margin-bottom: 24px;">
            Repita a senha
            <input type="password" name="password_confirmation" autocomplete="new-password" required style="display: block; width: 100%; padding: 8px;" />
            <small style="color: #f87171;"><?= e(error('password_confirmation')) ?></small>
        </label>

        <button type="submit" style="width: 100%; padding: 10px;">Salvar senha</button>
    </form>
</main>

PHP,
            stack::VUE => <<<'VUE'
<script setup>
import { Head, useForm } from '@inertiajs/vue3'
import { to } from '@mucrm/url'
import AppLayout from '@/layouts/AppLayout.vue'

defineOptions({ layout: AppLayout })

const props = defineProps({
    token: String,
    email: String,
})

const form = useForm({
    token: props.token,
    email: props.email,
    password: '',
    password_confirmation: '',
})

function submit() {
    form.post(to('password.update'), {
        onFinish: () => form.reset('password', 'password_confirmation'),
    })
}
</script>

<template>
    <Head title="Nova senha" />

    <main class="mx-auto w-full max-w-sm py-12">
        <h1 class="mb-6 text-2xl font-bold">Nova senha</h1>

        <form class="space-y-4" @submit.prevent="submit">
            <label class="block">
                <span class="text-sm">E-mail</span>
                <input v-model="form.email" type="email" autocomplete="email" required class="mt-1 block w-full rounded border px-3 py-2" />
                <small v-if="form.errors.email" class="text-red-600">{{ form.errors.email }}</small>
            </label>

            <label class="block">
                <span class="text-sm">Senha nova</span>
                <input v-model="form.password" type="password" autocomplete="new-password" required class="mt-1 block w-full rounded border px-3 py-2" />
                <small v-if="form.errors.password" class="text-red-600">{{ form.errors.password }}</small>
            </label>

            <label class="block">
                <span class="text-sm">Repita a senha</span>
                <input v-model="form.password_confirmation" type="password" autocomplete="new-password" required class="mt-1 block w-full rounded border px-3 py-2" />
                <small v-if="form.errors.password_confirmation" class="text-red-600">{{ form.errors.password_confirmation }}</small>
            </label>

            <button type="submit" class="w-full rounded bg-black px-3 py-2 text-white" :disabled="form.processing">Salvar senha</button>
        </form>
    </main>
</template>

VUE,
            default => <<<'JSX'
import { Head, useForm } from '@inertiajs/react'
import { to } from '@mucrm/url'
import AppLayout from '@/layouts/AppLayout'

export default function ResetPassword({ token, email }) {
    const form = useForm({ token, email, password: '', password_confirmation: '' })

    function submit(event) {
        event.preventDefault()
        form.post(to('password.update'), { onFinish: () => form.reset('password', 'password_confirmation') })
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
            <Head title="Nova senha" />

            <main className="mx-auto w-full max-w-sm py-12">
                <h1 className="mb-6 text-2xl font-bold">Nova senha</h1>

                <form className="space-y-4" onSubmit={submit}>
                    {field('email', 'E-mail', 'email', 'email')}
                    {field('password', 'Senha nova', 'password', 'new-password')}
                    {field('password_confirmation', 'Repita a senha', 'password', 'new-password')}

                    <button type="submit" className="w-full rounded bg-black px-3 py-2 text-white" disabled={form.processing}>Salvar senha</button>
                </form>
            </main>
        </>
    )
}

ResetPassword.layout = (page) => <AppLayout>{page}</AppLayout>

JSX,
        };
    }

    public static function verify_page(string $stack): string
    {
        return match ($stack) {
            stack::PHP => <<<'PHP'
<?php // Confirme seu e-mail. Handler: app/http/web/handlers/verification_handler.php ?>
<?php $flash = flash_message(); ?>

<main style="width: 100%; max-width: 420px;">
    <h1 style="margin: 0 0 16px; color: #f8fafc;">Confirme seu e-mail</h1>

    <p>Enviamos um link para <strong><?= e($email) ?></strong>. Abra o e-mail e clique no link para continuar.</p>

    <?php if ($flash): ?>
        <p style="color: <?= $flash['type'] === 'success' ? '#4ade80' : '#f87171' ?>;"><?= e($flash['message']) ?></p>
    <?php endif; ?>

    <form method="post" action="<?= e(to('verification.send')) ?>" style="margin-bottom: 12px;">
        <?= csrf() ?>
        <button type="submit" style="width: 100%; padding: 10px;">Enviar o link de novo</button>
    </form>

    <form method="post" action="<?= e(to('logout')) ?>">
        <?= csrf() ?>
        <button type="submit" style="width: 100%; padding: 10px;">Sair</button>
    </form>
</main>

PHP,
            stack::VUE => <<<'VUE'
<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3'
import { to } from '@mucrm/url'
import AppLayout from '@/layouts/AppLayout.vue'

defineOptions({ layout: AppLayout })

defineProps({
    email: String,
})

const form = useForm({})

function resend() {
    form.post(to('verification.send'))
}
</script>

<template>
    <Head title="Confirme seu e-mail" />

    <main class="mx-auto w-full max-w-sm py-12">
        <h1 class="mb-4 text-2xl font-bold">Confirme seu e-mail</h1>

        <p class="mb-6 text-sm">Enviamos um link para <strong>{{ email }}</strong>. Abra o e-mail e clique no link para continuar.</p>

        <p v-if="$page.flash?.success" class="mb-4 text-sm text-green-600">{{ $page.flash.success }}</p>
        <p v-if="$page.flash?.error" class="mb-4 text-sm text-red-600">{{ $page.flash.error }}</p>

        <button type="button" class="w-full rounded bg-black px-3 py-2 text-white" :disabled="form.processing" @click="resend">Enviar o link de novo</button>

        <Link :href="to('logout')" method="post" as="button" class="mt-3 w-full rounded border px-3 py-2">Sair</Link>
    </main>
</template>

VUE,
            default => <<<'JSX'
import { Head, Link, useForm, usePage } from '@inertiajs/react'
import { to } from '@mucrm/url'
import AppLayout from '@/layouts/AppLayout'

export default function VerifyEmail({ email }) {
    const { flash } = usePage()
    const form = useForm({})

    function resend() {
        form.post(to('verification.send'))
    }

    return (
        <>
            <Head title="Confirme seu e-mail" />

            <main className="mx-auto w-full max-w-sm py-12">
                <h1 className="mb-4 text-2xl font-bold">Confirme seu e-mail</h1>

                <p className="mb-6 text-sm">Enviamos um link para <strong>{email}</strong>. Abra o e-mail e clique no link para continuar.</p>

                {flash?.success && <p className="mb-4 text-sm text-green-600">{flash.success}</p>}
                {flash?.error && <p className="mb-4 text-sm text-red-600">{flash.error}</p>}

                <button type="button" className="w-full rounded bg-black px-3 py-2 text-white" disabled={form.processing} onClick={resend}>Enviar o link de novo</button>

                <Link href={to('logout')} method="post" as="button" className="mt-3 w-full rounded border px-3 py-2">Sair</Link>
            </main>
        </>
    )
}

VerifyEmail.layout = (page) => <AppLayout>{page}</AppLayout>

JSX,
        };
    }
}
