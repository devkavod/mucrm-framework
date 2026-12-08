<?php

namespace MUCRM\Tests\console;

use MUCRM\engine\console\{cron_run_command, jobs_run_command, maintenance_command};
use MUCRM\engine\foundation\maintenance;
use MUCRM\engine\template\view;

/**
 * php mucrm down / up: o arquivo storage/framework/down, a decisão por requisição
 * (503, cookie de acesso, /{segredo}), a página 503 e o cron/fila parados.
 */
class maintenance_test extends console_case
{
    protected function tearDown(): void
    {
        @unlink(maintenance::file());
        parent::tearDown();
    }

    public function test_down_and_up(): void
    {
        [$code, $output] = $this->run_command(maintenance_command::class, 'down');

        $this->assertSame(0, $code, $output);
        $this->assertTrue(maintenance::active());
        $this->assertStringContainsString('php mucrm up', $output);
        $this->assertSame(['time' => maintenance::data()['time'], 'secret' => null, 'retry' => null], maintenance::data());

        [$code, $output] = $this->run_command(maintenance_command::class, 'up');

        $this->assertSame(0, $code);
        $this->assertStringContainsString('voltou ao ar', $output);
        $this->assertFalse(maintenance::active());

        [$code, $output] = $this->run_command(maintenance_command::class, 'up');

        $this->assertSame(0, $code);
        $this->assertStringContainsString('não estava em manutenção', $output);
    }

    public function test_down_options(): void
    {
        [$code, $output] = $this->run_command(maintenance_command::class, 'down', '--secret=deploy-42', '--retry=60');

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('/deploy-42', $output);
        $this->assertSame('deploy-42', maintenance::data()['secret']);
        $this->assertSame(60, maintenance::data()['retry']);

        // Rodar de novo troca as opções; --secret sozinho gera um segredo.
        [$code, $output] = $this->run_command(maintenance_command::class, 'down', '--secret');

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('já estava em manutenção', $output);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', (string) maintenance::data()['secret']);
        $this->assertNull(maintenance::data()['retry']);
    }

    public function test_down_rejects_bad_options(): void
    {
        foreach (['--secret=a/b', '--retry=abc', '--retry=0', '--force'] as $arg) {
            [$code, $output] = $this->run_command(maintenance_command::class, 'down', $arg);

            $this->assertSame(1, $code, $arg);
            $this->assertStringContainsString('ERRO', $output, $arg);
            $this->assertFalse(maintenance::active(), $arg);
        }

        $this->assertSame(1, $this->run_command(maintenance_command::class, 'up', '--x')[0]);
    }

    public function test_decide(): void
    {
        $this->assertSame('up', maintenance::decide('/', []));

        maintenance::enable();
        $this->assertSame('down', maintenance::decide('/', []));
        $this->assertSame('down', maintenance::decide('/qualquer', []));

        maintenance::enable('segredo');
        $this->assertSame('bypass', maintenance::decide('/segredo', []));
        $this->assertSame('bypass', maintenance::decide('segredo/', []));
        $this->assertSame('down', maintenance::decide('/outro', []));
        $this->assertSame('down', maintenance::decide('/', [maintenance::COOKIE => 'errado']));
        $this->assertSame('down', maintenance::decide('/', [maintenance::COOKIE => 'segredo']));
        $this->assertSame('pass', maintenance::decide('/admin', [maintenance::COOKIE => maintenance::token('segredo')]));

        // Um segredo novo invalida o cookie antigo.
        maintenance::enable('outro');
        $this->assertSame('down', maintenance::decide('/admin', [maintenance::COOKIE => maintenance::token('segredo')]));
    }

    public function test_unreadable_file_still_means_down(): void
    {
        $this->put('storage/framework/down', 'isto não é json');

        $this->assertTrue(maintenance::active());
        $this->assertSame('down', maintenance::decide('/x', []));
    }

    public function test_page_is_json_for_api_and_html_otherwise(): void
    {
        maintenance::enable();

        [$type, $body] = maintenance::page('/api/users');
        $this->assertSame('application/json', $type);
        $this->assertSame(['success' => false, 'code' => 503, 'error' => 'Aplicação em manutenção.'], json_decode($body, true));

        $this->assertSame('application/json', maintenance::page('/', 'application/json, text/plain')[0]);

        [$type, $body] = maintenance::page('/');
        $this->assertSame('text/html', $type);
        $this->assertStringContainsString('<title>503 | Em manutenção</title>', $body);
    }

    public function test_theme_503_page_wins(): void
    {
        $this->put('themes/default/errors/503.mucrm.php', 'volto já: <?= (int) ($retry ?? 0) ?>');
        maintenance::enable(null, 30);

        $this->assertSame('volto já: 30', maintenance::page('/')[1]);
        $this->assertSame('volto já: 0', view::render_error(503));
    }

    public function test_cron_and_jobs_wait_while_down(): void
    {
        maintenance::enable();

        foreach ([[cron_run_command::class, 'cron:run'], [jobs_run_command::class, 'jobs:run']] as [$command, $name]) {
            [$code, $output] = $this->run_command($command, $name);

            $this->assertSame(0, $code, $name);
            $this->assertStringContainsString('manutenção', $output, $name);
            $this->assertStringNotContainsString(' ok', $output, $name);
        }
    }
}
