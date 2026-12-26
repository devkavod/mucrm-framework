<?php

namespace MUCRM\Tests\console;

use MUCRM\engine\support\config\config_write;

/**
 * config_write regrava o arquivo inteiro: num config que lê o .env, isso trocaria cada
 * env('...') pelo valor de agora. Ele recusa e não mexe no arquivo.
 */
class config_write_env_test extends console_case
{
    public function test_refuses_a_file_that_reads_the_env(): void
    {
        $source = "<?php\nreturn [\n    'theme' => 'default',\n    'password' => env('DB_PASSWORD', ''),\n];\n";
        $this->put('config/envtest.php', $source);

        try {
            config_write::set('envtest.theme', 'outro');
            $this->fail('config_write gravou um arquivo que usa env().');
        } catch (\Exception $e) {
            $this->assertStringContainsString('Mude o valor no .env', $e->getMessage());
        }

        $this->assertSame($source, $this->read('config/envtest.php'));
    }

    public function test_still_writes_files_without_env(): void
    {
        $this->put('config/envtest.php', "<?php\n\nreturn [\n    'theme' => 'default',\n];\n");

        $this->assertTrue(config_write::set('envtest.theme', 'outro'));
        $this->assertSame('outro', (require base_path('config/envtest.php'))['theme']);
    }

    public function test_writes_each_value_without_changing_it(): void
    {
        $this->put('config/shop.php', "<?php\n\nreturn ['name' => 'Loja'];\n");

        $values = [
            'host'      => ['127.0.0.1', '127.0.0.1'],
            'lan'       => ['10.100.200.100', '10.100.200.100'],
            'version'   => ['1.2.3', '1.2.3'],
            'tax'       => ['1.5', 1.5],
            'pin'       => ['0123', '0123'],
            'card'      => ['99999999999999999999', '99999999999999999999'],
            'limit'     => ['32.767', 32767],
            'big'       => ['1.250.000', 1250000],
            'port'      => ['587', 587],
            'zero'      => ['0', 0],
            'on'        => ['true', true],
            'greeting'  => ['Olá (teste), use array (1) e d\'água', 'Olá (teste), use array (1) e d\'água'],
            'list'      => [['a', '2'], ['a', 2]],
            'empty'     => [[], []],
            'nested'    => [['x' => ['y' => null]], ['x' => ['y' => null]]],
        ];

        foreach ($values as $key => [$sent]) {
            config_write::set("shop.{$key}", $sent);
        }

        $saved = include base_path('config/shop.php');

        foreach ($values as $key => [, $expected]) {
            $this->assertSame($expected, $saved[$key], $key);
        }

        $this->assertSame('Loja', $saved['name']);
    }
}
