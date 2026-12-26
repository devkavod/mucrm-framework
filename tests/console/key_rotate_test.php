<?php

namespace MUCRM\Tests\console;

use MUCRM\engine\console\application;
use MUCRM\engine\console\jobs_restart_command;
use MUCRM\engine\console\key_rotate_command;
use MUCRM\engine\core\config;
use MUCRM\engine\queue\queue;
use MUCRM\engine\queue\worker;
use MUCRM\engine\support\crypt;
use MUCRM\engine\support\env;
use MUCRM\engine\support\url_signer;

/**
 * key:rotate e jobs:restart. A rotação de verdade (crypt, fila, URL) está em
 * tests/support/key_rotation_test.php; aqui, o que o comando grava e as recusas.
 */
class key_rotate_test extends console_case
{
    private const ENV_CONFIG = "<?php\r\n\r\nreturn [\r\n    'app_key' => env('APP_KEY', ''),\r\n    'previous_keys' => env('APP_PREVIOUS_KEYS', ''),\r\n];\r\n";

    private ?string $envBackup    = null;
    private ?string $configBackup = null;

    protected function setUp(): void
    {
        parent::setUp();

        // O .env e o config/system.php da raiz de teste podem existir de outro teste.
        $this->envBackup    = is_file(base_path('.env')) ? (string) file_get_contents(base_path('.env')) : null;
        $this->configBackup = is_file(base_path('config/system.php')) ? (string) file_get_contents(base_path('config/system.php')) : null;
        @unlink(worker::restart_file());
    }

    protected function tearDown(): void
    {
        $this->restore('.env', $this->envBackup);
        $this->restore('config/system.php', $this->configBackup);
        @unlink(worker::restart_file());
        env::reset();
        config::set('system.app_key', '');
        config::set('system.previous_keys', '');

        parent::tearDown();
    }

    public function test_compiled_cache_with_the_old_key_is_deleted(): void
    {
        $cache = 'storage/framework/cache/config.php';
        $this->put('config/system.php', self::ENV_CONFIG);
        $this->put('.env', "APP_KEY=velha\n");
        $this->put($cache, "<?php return ['system' => ['app_key' => 'velha']];\n");

        [$code, $output] = $this->rotate();

        $this->assertSame(0, $code, $output);
        $this->assertFileDoesNotExist(base_path($cache));
        $this->assertStringContainsString('run php mucrm cache:compile', $output);

        // Sem cache compilado, não há o que avisar.
        $this->assertStringNotContainsString('cache:compile', $this->rotate()[1]);

        // key:generate também grava uma chave nova.
        $this->put('.env', "APP_KEY=\n");
        $this->put($cache, "<?php return ['system' => ['app_key' => '']];\n");
        [$code] = $this->run_command(\MUCRM\engine\console\key_generate_command::class, 'key:generate');
        $this->assertSame(0, $code);
        $this->assertFileDoesNotExist(base_path($cache));
    }

    private function restore(string $relative, ?string $contents): void
    {
        if ($contents === null) {
            @unlink(base_path($relative));

            return;
        }

        file_put_contents(base_path($relative), $contents);
    }

    /** @return array{0: int, 1: string} */
    private function rotate(string ...$args): array
    {
        return $this->run_command(key_rotate_command::class, 'key:rotate', ...$args);
    }

    /** Lê o .env como o config leria depois do comando. */
    private function env_values(): array
    {
        return env::parse($this->read('.env'));
    }

    // ─── .env ───────────────────────────────────────────────────────────────

    public function test_rotates_in_env_and_keeps_the_old_key_as_previous(): void
    {
        $this->put('config/system.php', self::ENV_CONFIG);
        $this->put('.env', "APP_NAME=Empresa\r\nAPP_KEY=chave-antiga\r\nAPP_ENV=production\r\n");

        [$code, $output] = $this->rotate();

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('New APP_KEY written to .env', $output);
        $this->assertStringContainsString('jobs:restart', $output);

        $source = $this->read('.env');
        $values = $this->env_values();

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $values['APP_KEY']);
        $this->assertSame('chave-antiga', $values['APP_PREVIOUS_KEYS']);
        $this->assertMatchesRegularExpression("/^APP_NAME=Empresa\r\nAPP_KEY=[0-9a-f]{64}\r\nAPP_PREVIOUS_KEYS=chave-antiga\r\nAPP_ENV=production\r\n$/", $source, 'CRLF mantido, nova linha logo abaixo da APP_KEY');
        $this->assertFileExists(worker::restart_file(), 'pede o reinício dos workers');
    }

    public function test_second_rotation_puts_the_newest_previous_first_and_keep_cuts(): void
    {
        $this->put('config/system.php', self::ENV_CONFIG);
        $this->put('.env', "APP_KEY=k1\nAPP_PREVIOUS_KEYS=\"k0, legacy\"\n");

        $this->assertSame(0, $this->rotate()[0]);
        $k2 = $this->env_values()['APP_KEY'];
        $this->assertSame('k1,k0,legacy', $this->env_values()['APP_PREVIOUS_KEYS']);

        $this->assertSame(0, $this->rotate()[0]);
        $this->assertSame("{$k2},k1,k0,legacy", $this->env_values()['APP_PREVIOUS_KEYS']);

        $this->assertSame(0, $this->rotate('--keep=2')[0]);
        $previous = explode(',', $this->env_values()['APP_PREVIOUS_KEYS']);
        $this->assertCount(2, $previous);
        $this->assertSame($k2, $previous[1]);
        $this->assertStringNotContainsString("\r", $this->read('.env'), 'LF mantido');
    }

    public function test_after_rotation_old_data_jobs_and_links_still_work(): void
    {
        $this->put('config/system.php', self::ENV_CONFIG);
        $this->put('.env', "APP_KEY=chave-de-2025\n");

        // Antes: cifrado, assinado e enfileirado com a chave de 2025.
        config::set('system.app_key', 'chave-de-2025');
        config::set('system.previous_keys', '');

        $secret  = crypt::encrypt_string('salário 8500');
        $link    = url_signer::sign('https://erp.empresa.com.br/holerite/42', 60);
        $payload = queue::serialize_job(new \MUCRM\Tests\console\rotate_probe_job(['n' => 1]));
        $mac     = $payload['mac'];
        unset($payload['mac']);

        $this->assertSame(0, $this->rotate()[0]);

        // Depois: a configuração lida do .env novo.
        env::reset();
        $config = require base_path('config/system.php');
        config::set('system.app_key', $config['app_key']);
        config::set('system.previous_keys', $config['previous_keys']);

        $this->assertNotSame('chave-de-2025', $config['app_key']);
        $this->assertSame('salário 8500', crypt::decrypt_string($secret));
        $this->assertTrue(url_signer::valid($link));
        $this->assertTrue(queue::verify_payload($payload, $mac));
        $this->assertTrue(crypt::is_current(crypt::reencrypt($secret)));
    }

    public function test_refuses_when_config_does_not_read_previous_keys(): void
    {
        $config = "<?php\nreturn [\n    'app_key' => env('APP_KEY', ''),\n];\n";
        $this->put('config/system.php', $config);
        $this->put('.env', "APP_KEY=chave-antiga\n");

        [$code, $output] = $this->rotate();

        $this->assertSame(1, $code);
        $this->assertStringContainsString("'previous_keys' => env('APP_PREVIOUS_KEYS', ''),", $output);
        $this->assertSame("APP_KEY=chave-antiga\n", $this->read('.env'));
        $this->assertFileDoesNotExist(worker::restart_file());
    }

    public function test_refuses_an_empty_key_or_missing_env(): void
    {
        $this->put('config/system.php', self::ENV_CONFIG);
        $this->put('.env', "APP_KEY=\n");

        [$code, $output] = $this->rotate();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('key:generate', $output);
        $this->assertSame("APP_KEY=\n", $this->read('.env'));

        unlink(base_path('.env'));

        [$code, $output] = $this->rotate();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('.env does not exist', $output);
    }

    public function test_bad_options(): void
    {
        $this->put('config/system.php', self::ENV_CONFIG);
        $this->put('.env', "APP_KEY=k\n");

        foreach (['--keep=0', '--keep=x', '--force'] as $option) {
            [$code, $output] = $this->rotate($option);

            $this->assertSame(1, $code, $option);
            $this->assertStringContainsString('Usage: php mucrm key:rotate [--keep=N]', $output);
        }

        $this->assertSame("APP_KEY=k\n", $this->read('.env'));
    }

    // ─── config/system.php ──────────────────────────────────────────────────

    public function test_rotates_inside_config_system_php(): void
    {
        $this->put('config/system.php', "<?php\n\nreturn [\n    // Chave.\n    'app_key' => 'chave-antiga',\n    'previous_keys' => '',\n\n    'debug' => false,\n];\n");

        [$code, $output] = $this->rotate();

        $this->assertSame(0, $code, $output);

        $config = require base_path('config/system.php');

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $config['app_key']);
        $this->assertSame('chave-antiga', $config['previous_keys']);
        $this->assertFalse($config['debug']);
        $this->assertStringContainsString("    // Chave.\n", $this->read('config/system.php'));
    }

    public function test_config_without_previous_keys_or_with_a_list_is_refused(): void
    {
        $missing = "<?php\nreturn [\n    'app_key' => 'k',\n];\n";
        $this->put('config/system.php', $missing);

        [$code, $output] = $this->rotate();
        $this->assertSame(1, $code);
        $this->assertStringContainsString("'previous_keys' => '',", $output);
        $this->assertSame($missing, $this->read('config/system.php'));

        $list = "<?php\nreturn [\n    'app_key' => 'k',\n    'previous_keys' => ['a', 'b'],\n];\n";
        $this->put('config/system.php', $list);

        [$code, $output] = $this->rotate();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('comma-separated text', $output);
        $this->assertSame($list, $this->read('config/system.php'));

        $empty = "<?php\nreturn [\n    'app_key' => '',\n    'previous_keys' => '',\n];\n";
        $this->put('config/system.php', $empty);

        [$code, $output] = $this->rotate();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('key:generate', $output);
    }

    public function test_next_previous_list(): void
    {
        $this->assertSame(['atual', 'a', 'b'], key_rotate_command::next_previous('atual', ['a', ' b ', '', 'atual', 'a'], null));
        $this->assertSame(['atual'], key_rotate_command::next_previous('atual', ['a', 'b'], 1));
    }

    // ─── jobs:restart e registro ────────────────────────────────────────────

    public function test_jobs_restart_writes_the_request(): void
    {
        $before = microtime(true);
        usleep(1000);

        [$code, $output] = $this->run_command(jobs_restart_command::class, 'jobs:restart');

        $this->assertSame(0, $code);
        $this->assertStringContainsString('Restart requested', $output);
        $this->assertTrue(worker::restart_requested_after($before));

        [$code] = $this->run_command(jobs_restart_command::class, 'jobs:restart', '--agora');
        $this->assertSame(1, $code);
    }

    public function test_commands_are_registered_and_run_without_boot(): void
    {
        $app = new application();

        $this->assertTrue($app->has('key:rotate'));
        $this->assertTrue($app->has('jobs:restart'));
        $this->assertFalse($app->requires_boot('key:rotate'));
        $this->assertFalse($app->requires_boot('jobs:restart'));
    }
}

/** Job só para gerar um payload assinado. */
class rotate_probe_job extends \MUCRM\engine\queue\job
{
    public function handle(): void
    {
    }
}
