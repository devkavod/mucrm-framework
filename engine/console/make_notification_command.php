<?php

namespace MUCRM\engine\console;

/**
 * make:notification — cria uma notificação e o e-mail dela.
 *
 *   php mucrm make:notification invoice_paid
 *       → app/shared/notifications/invoice_paid_notification.php
 *       → app/shared/mailers/invoice_paid_mail.php + themes/{tema}/emails/invoice_paid.mucrm.php
 *   php mucrm make:notification invoice_paid --module=finance   (tudo dentro do módulo)
 *
 * Se o e-mail com o mesmo nome já existir, a notificação usa ele e não cria outro.
 * Envio: $customer->notify(new invoice_paid_notification(['invoice' => $invoice->number])).
 */
final class make_notification_command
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

            $module = generator::module($flags['module'] ?? null);
            $class  = scaffolding::ensure_suffix(scaffolding::snake($positionals[0]), 'notification');
            scaffolding::assert_identifier($class, 'Nome da notificação');

            $base   = (string) preg_replace('/_notification$/', '', $class);
            $target = generator::place('notifications', $class, $module);
            $mail   = make_mail_command::files($base, $module);

            $files = [$target['path'] => $this->stub($target['namespace'], $class, $mail['namespace'], $mail['class'])];

            // E-mail já existe: só a notificação é nova.
            $mailPath = array_key_first($mail['files']);

            if (!is_file($mailPath)) {
                $files += $mail['files'];
            }

            scaffolding::write_files($files);

            foreach (array_keys($files) as $path) {
                $out->line('Criado: ' . scaffolding::relative($path));
            }

            if (is_file($mailPath) && !isset($files[$mailPath])) {
                $out->line('Usa o e-mail que já existe: ' . scaffolding::relative($mailPath));
            }

            return 0;
        } catch (\Throwable $e) {
            return scaffolding::fail($out, $e, $this->usage(...));
        }
    }

    private function stub(string $namespace, string $class, string $mailNamespace, string $mailClass): string
    {
        return <<<PHP
<?php

/**
 * Gerado pelo MUCRM Framework.
 * Em caso de dúvidas, acesse: https://mucrm.com.br/docs
 */

namespace {$namespace};

use MUCRM\\engine\\mail\\mail;
use MUCRM\\engine\\notification\\notification;
use {$mailNamespace}\\{$mailClass};

/**
 * \$customer->notify(new {$class}(['invoice' => \$invoice->number]));
 */
class {$class} extends notification
{
    /** Pela fila (php mucrm jobs:work): a tela não espera o servidor de e-mail. */
    public bool \$queue = true;

    /**
     * @param array<string, mixed> \$data Só valores simples (vão para a view do e-mail).
     */
    public function __construct(private array \$data = [])
    {
    }

    /** Canais: mail, database, webhook. */
    public function via(object \$notifiable): array
    {
        return ['mail'];
    }

    public function to_mail(object \$notifiable): ?mail
    {
        return new {$mailClass}(['name' => \$notifiable->name ?? null] + \$this->data);
    }
}

PHP;
    }

    private function usage(output $out): void
    {
        $out->error('Uso:');
        $out->error('  php mucrm make:notification invoice_paid');
        $out->error('  php mucrm make:notification invoice_paid --module=finance');
    }
}
