<?php

namespace MUCRM\Tests\console;

use MUCRM\engine\console\{application, key_generate_command};

class key_generate_test extends console_case
{
    /** @return array{0: int, 1: string} */
    private function generate(string ...$args): array
    {
        return $this->run_command(key_generate_command::class, 'key:generate', ...$args);
    }

    public function test_fills_an_empty_key_and_keeps_the_rest(): void
    {
        $this->put('config/system.php', "<?php\r\n\r\nreturn [\r\n    // Chave da aplicação.\r\n    'app_key' => '',\r\n\r\n    'debug' => true,\r\n];\r\n");

        [$code, $output] = $this->generate();

        $this->assertSame(0, $code, $output);
        $this->assertSame('app_key gerada em config/system.php.', $output);

        $source = $this->read('config/system.php');
        $this->assertMatchesRegularExpression("/^    'app_key' => '[0-9a-f]{64}',\r$/m", $source);
        $this->assertStringContainsString("// Chave da aplicação.\r\n", $source);
        $this->assertStringEndsWith("\r\n\r\n    'debug' => true,\r\n];\r\n", $source);

        $config = require base_path('config/system.php');
        $this->assertSame(64, strlen($config['app_key']));
    }

    public function test_never_replaces_an_existing_key(): void
    {
        $original = "<?php\nreturn [\n    \"app_key\" => \"minha-chave\",\n];\n";
        $this->put('config/system.php', $original);

        [$code, $output] = $this->generate();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('já está definida', $output);
        $this->assertSame($original, $this->read('config/system.php'));
    }

    public function test_show_only_prints(): void
    {
        $this->put('config/system.php', "<?php\nreturn ['app_key' => ''];\n");

        [$code, $output] = $this->generate('--show');

        $this->assertSame(0, $code);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $output);
        $this->assertSame("<?php\nreturn ['app_key' => ''];\n", $this->read('config/system.php'));
    }

    public function test_missing_key_or_bad_option(): void
    {
        $this->put('config/system.php', "<?php\nreturn ['debug' => true];\n");

        [$code, $output] = $this->generate();
        $this->assertSame(1, $code);
        $this->assertMatchesRegularExpression("/'app_key' => '[0-9a-f]{64}',/", $output);

        $this->assertSame(1, $this->generate('--force')[0], 'Não existe --force.');
    }

    public function test_runs_without_booting_the_engine(): void
    {
        $this->assertFalse((new application())->requires_boot('key:generate'));
    }

    // ─── Chave no .env ('app_key' => env('APP_KEY', '')) ─────────────────────

    private const ENV_CONFIG = "<?php\nreturn ['app_key' => env('APP_KEY', '')];\n";

    public function test_fills_the_empty_key_in_the_env_file(): void
    {
        $this->put('config/system.php', self::ENV_CONFIG);
        $this->put('.env', "APP_ENV=local\r\nAPP_KEY=\r\nDB_HOST=127.0.0.1\r\n");

        [$code, $output] = $this->generate();

        $this->assertSame(0, $code, $output);
        $this->assertSame('APP_KEY gerada no .env.', $output);
        $this->assertMatchesRegularExpression("/^APP_ENV=local\r\nAPP_KEY=[0-9a-f]{64}\r\nDB_HOST=127\\.0\\.0\\.1\r\n$/", $this->read('.env'));
        $this->assertSame(self::ENV_CONFIG, $this->read('config/system.php'));
    }

    public function test_appends_the_key_when_the_env_has_no_line(): void
    {
        $this->put('config/system.php', self::ENV_CONFIG);
        $this->put('.env', 'DB_HOST=127.0.0.1');

        $this->assertSame(0, $this->generate()[0]);
        $this->assertMatchesRegularExpression("/^DB_HOST=127\\.0\\.0\\.1\nAPP_KEY=[0-9a-f]{64}\n$/", $this->read('.env'));
    }

    public function test_never_replaces_a_key_in_the_env_file(): void
    {
        $this->put('config/system.php', self::ENV_CONFIG);
        $this->put('.env', "APP_KEY=\"minha-chave\"\n");

        [$code, $output] = $this->generate();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('já está definida no .env', $output);
        $this->assertSame("APP_KEY=\"minha-chave\"\n", $this->read('.env'));
    }

    public function test_env_file_missing(): void
    {
        $this->put('config/system.php', self::ENV_CONFIG);
        $this->put('.env.example', "APP_KEY=\n");

        [$code, $output] = $this->generate();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('cp .env.example .env', $output);
        $this->assertFileDoesNotExist(base_path('.env'));
    }
}
