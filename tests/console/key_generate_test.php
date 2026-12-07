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
}
