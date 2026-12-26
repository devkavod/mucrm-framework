<?php

namespace MUCRM\Tests\console;

use MUCRM\engine\console\{make_auth_command, make_command_command, make_data_command, make_event_command, make_handler_command, make_job_command, make_mail_command, make_middleware_command, make_migration_command, make_model_command, make_module_command, make_notification_command, make_seeder_command, publish_file_command};
use MUCRM\engine\core\config;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Nomes que o PHP não aceita como classe, o id da migration do make:model -m e o fuso do
 * nome das migrations.
 */
class generated_names_test extends console_case
{
    /** @return array<string, array{0: class-string, 1: string, 2: string, 3?: string}> */
    public static function refused(): array
    {
        return [
            'model list'                => [make_model_command::class, 'make:model', 'list'],
            'model Class'               => [make_model_command::class, 'make:model', 'Class'],
            'model string'              => [make_model_command::class, 'make:model', 'string'],
            'model schema'              => [make_model_command::class, 'make:model', 'schema'],
            'model has_uuids'           => [make_model_command::class, 'make:model', 'has_uuids', '--uuid'],
            'event match'               => [make_event_command::class, 'make:event', 'match'],
            'middleware static'         => [make_middleware_command::class, 'make:middleware', 'static'],
            'data data'                 => [make_data_command::class, 'make:data', 'data'],
            'job job'                   => [make_job_command::class, 'make:job', 'job'],
            'command command'           => [make_command_command::class, 'make:command', 'command'],
            'mail mail'                 => [make_mail_command::class, 'make:mail', 'mail'],
            'notification notification' => [make_notification_command::class, 'make:notification', 'notification'],
            'seeder seeder'             => [make_seeder_command::class, 'make:seeder', 'seeder'],
        ];
    }

    #[DataProvider('refused')]
    public function test_names_php_cannot_load_are_refused(string $class, string $command, string ...$args): void
    {
        [$code, $output] = $this->run_command($class, $command, ...$args);

        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString('ERROR:', $output);
        $this->assertSame([], glob(base_path('app/{shared,http,console}/*/*.php'), GLOB_BRACE) ?: []);
    }

    public function test_names_with_suffix_and_modules_may_use_those_words(): void
    {
        config::set('system.stack', 'php');

        foreach ([[make_handler_command::class, 'make:handler', 'List'], [make_job_command::class, 'make:job', 'print'],
            [make_data_command::class, 'make:data', 'class'], [make_module_command::class, 'make:module', 'list']] as [$class, $command, $name]) {
            [$code, $output] = $this->run_command($class, $command, $name);
            $this->assertSame(0, $code, $output);
        }

        foreach (['app/http/list_handler.php', 'app/shared/jobs/print_job.php', 'app/http/data/class_data.php'] as $file) {
            exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg(base_path($file)) . ' 2>&1', $lines, $status);
            $this->assertSame(0, $status, implode("\n", $lines));
        }
    }

    public function test_model_migration_follows_the_uuid_choice(): void
    {
        $this->assertSame(0, $this->run_command(make_model_command::class, 'make:model', 'invoice', '-m', '--uuid')[0]);
        $this->assertStringContainsString('use has_uuids;', $this->read('app/shared/models/invoice.php'));
        $this->assertStringContainsString("            \$table->uuid('id')->primary();\n            \$table->timestamps();", $this->migration('create_invoices_table'));

        $this->assertSame(0, $this->run_command(make_model_command::class, 'make:model', 'order', '-m')[0]);
        $this->assertStringNotContainsString('has_uuids', $this->read('app/shared/models/order.php'));
        $this->assertStringContainsString('            $table->id();', $this->migration('create_orders_table'));

        // --no-uuid, o antigo jeito de pedir o número, continua aceito.
        $this->assertSame(0, $this->run_command(make_model_command::class, 'make:model', 'payment', '-m', '--no-uuid')[0]);
        $this->assertStringNotContainsString('has_uuids', $this->read('app/shared/models/payment.php'));

        // make:migration sozinho também usa o id numérico.
        $this->assertSame(0, $this->run_command(make_migration_command::class, 'make:migration', '--create=clients')[0]);
        $this->assertStringContainsString('            $table->id();', $this->migration('create_clients_table'));
    }

    public function test_every_command_names_migrations_in_the_project_time_zone(): void
    {
        $saved = config::get('system.timezone');
        $php   = date_default_timezone_get();

        try {
            // O PHP num fuso, o projeto em outro (os comandos que não sobem o motor rodam assim).
            date_default_timezone_set('Pacific/Kiritimati');
            config::set('system.timezone', 'Pacific/Pago_Pago');
            config::set('system.stack', 'php');
            $this->put('routes/web.php', "<?php\n");

            $this->run_command(make_migration_command::class, 'make:migration', '--create=a_first');
            $this->run_command(publish_file_command::class, 'publish:roles');
            $this->run_command(make_auth_command::class, 'make:auth');

            $files = glob(base_path('database/migrations/*.php')) ?: [];
            $this->assertCount(5, $files);
            $zone = new \DateTimeZone('Pacific/Pago_Pago');

            foreach ($files as $file) {
                $stamp = \DateTimeImmutable::createFromFormat('Y_m_d_His', substr(basename($file), 0, 17), $zone);
                $this->assertEqualsWithDelta(time(), $stamp->getTimestamp(), 10, basename($file));
            }
        } finally {
            date_default_timezone_set($php);
            config::set('system.timezone', $saved);
        }
    }

    private function migration(string $name): string
    {
        $files = glob(base_path("database/migrations/*_{$name}.php")) ?: [];
        $this->assertCount(1, $files);

        return (string) file_get_contents($files[0]);
    }
}
