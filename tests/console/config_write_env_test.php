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
}
