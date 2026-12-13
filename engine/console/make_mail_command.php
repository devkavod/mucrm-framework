<?php

namespace MUCRM\engine\console;

use MUCRM\engine\core\kernel;

/**
 * make:mail — cria um e-mail (classe + view).
 *
 *   php mucrm make:mail invoice_paid
 *       → app/shared/mailers/invoice_paid_mail.php
 *       → themes/{tema}/emails/invoice_paid.mucrm.php            (view emails.invoice_paid)
 *   php mucrm make:mail invoice_paid --module=finance
 *       → app/modules/finance/mailers/invoice_paid_mail.php
 *       → app/modules/finance/views/emails/invoice_paid.mucrm.php (view finance.emails.invoice_paid)
 *
 * Envio: mailer::send($customer->email, new invoice_paid_mail([...])) ou mailer::queue(...).
 */
final class make_mail_command
{
    /**
     * @param list<string> $argv Argumentos no formato do CLI: [0 => 'mucrm', 1 => comando, 2.. => argumentos].
     */
    public function handle(array $argv, output $out): int
    {
        try {
            [$positionals, $flags] = scaffolding::parse_argv($argv);

            if ($positionals === []) {
                $this->usage($out);

                return 1;
            }

            $mail = self::files($positionals[0], generator::module($flags['module'] ?? null));

            scaffolding::write_files($mail['files']);

            foreach (array_keys($mail['files']) as $path) {
                $out->line('Criado: ' . scaffolding::relative($path));
            }

            $out->line("Envie com: mailer::queue(\$customer->email, new {$mail['class']}([...]));");

            return 0;
        } catch (\Throwable $e) {
            return scaffolding::fail($out, $e, $this->usage(...));
        }
    }

    /**
     * Arquivos do e-mail (também usado pelo make:notification).
     *
     * @return array{class: string, namespace: string, view: string, files: array<string, string>}
     */
    public static function files(string $rawName, ?string $module): array
    {
        $class = scaffolding::ensure_suffix(scaffolding::snake($rawName), 'mail');
        scaffolding::assert_identifier($class, 'Nome do e-mail');

        $base   = (string) preg_replace('/_mail$/', '', $class);
        $target = generator::place('mailers', $class, $module);

        if ($module !== null) {
            $view     = "{$module}.emails.{$base}";
            $viewPath = kernel::base_path("app/modules/{$module}/views/emails/{$base}.mucrm.php");
        } else {
            $view     = "emails.{$base}";
            $viewPath = kernel::base_path('themes/' . generator::theme() . "/emails/{$base}.mucrm.php");
        }

        return [
            'class'     => $class,
            'namespace' => $target['namespace'],
            'view'      => $view,
            'files'     => [
                $target['path'] => self::class_stub($target['namespace'], $class, $view, self::subject($base)),
                $viewPath       => self::view_stub($target['namespace'] . '\\' . $class),
            ],
        ];
    }

    /** invoice_paid → "Invoice paid" (o projeto troca pelo assunto de verdade). */
    private static function subject(string $base): string
    {
        return ucfirst(str_replace('_', ' ', $base));
    }

    private static function class_stub(string $namespace, string $class, string $view, string $subject): string
    {
        return <<<PHP
<?php

/**
 * Gerado pelo MUCRM Framework.
 * Em caso de dúvidas, acesse: https://mucrm.com.br/docs
 */

namespace {$namespace};

use MUCRM\\engine\\mail\\mail;

/**
 * mailer::send(\$customer->email, new {$class}(['name' => \$customer->name]));
 * mailer::queue(...) envia pela fila.
 */
class {$class} extends mail
{
    /**
     * @param array<string, mixed> \$data Dados da view (só valores simples: o e-mail pode ir pela fila).
     */
    public function __construct(private array \$data = [])
    {
        // Cópia, resposta e anexo: \$this->bcc('financeiro@empresa.com.br')->attach_from_storage(...);
    }

    public function view(): string
    {
        return '{$view}';
    }

    public function subject(): string
    {
        return '{$subject}';
    }

    public function data(): array
    {
        return \$this->data;
    }
}

PHP;
    }

    private static function view_stub(string $class): string
    {
        return <<<PHP
<?php // E-mail: {$class}. Os dados vêm de data(). ?>
<div style="font-family: Arial, sans-serif; max-width: 560px; margin: 0 auto; color: #1f2937;">
    <p>Olá<?= isset(\$name) ? ', ' . e(\$name) : '' ?>.</p>

    <p>Escreva aqui a mensagem.</p>
</div>

PHP;
    }

    private function usage(output $out): void
    {
        $out->error('Uso:');
        $out->error('  php mucrm make:mail invoice_paid');
        $out->error('  php mucrm make:mail invoice_paid --module=finance');
    }
}
