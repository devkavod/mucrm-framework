<?php

namespace MUCRM\Tests\support;

use MUCRM\engine\support\env;
use PHPUnit\Framework\TestCase;

/**
 * env() e o arquivo .env.
 */
class env_test extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/mucrm_env_' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        @unlink($this->dir . '/.env');
        @rmdir($this->dir);
        putenv('MUCRM_TEST_FROM_SERVER');
        env::reset();
    }

    private function load(string $content): void
    {
        file_put_contents($this->dir . '/.env', $content);
        env::load($this->dir);
    }

    public function test_reads_values_comments_and_quotes(): void
    {
        $this->load(implode("\r\n", [
            '# banco',
            'DB_HOST=10.0.0.5',
            'DB_PASSWORD="senha com espaço # e cerquilha"',
            "APP_NAME='Loja \"do\" Zé'",
            'export MAIL_PORT=587',
            'MAIL_HOST=smtp.exemplo.com # comentário no fim',
            'COLOR=#fff',
            'MULTI="linha 1\nlinha 2"',
            'VAZIO=',
            'linha sem igual',
            '9INVALIDO=x',
        ]));

        $this->assertSame('10.0.0.5', env('DB_HOST'));
        $this->assertSame('senha com espaço # e cerquilha', env('DB_PASSWORD'));
        $this->assertSame('Loja "do" Zé', env('APP_NAME'));
        $this->assertSame('587', env('MAIL_PORT'));
        $this->assertSame('smtp.exemplo.com', env('MAIL_HOST'));
        $this->assertSame('#fff', env('COLOR'));
        $this->assertSame("linha 1\nlinha 2", env('MULTI'));
        $this->assertSame('', env('VAZIO', 'padrão'));
        $this->assertNull(env('9INVALIDO'));
    }

    public function test_byte_order_mark_does_not_hide_the_first_variable(): void
    {
        $this->load("\u{FEFF}DB_HOST=10.0.0.5\r\nDB_PORT=3306");

        $this->assertSame('10.0.0.5', env('DB_HOST'));
        $this->assertSame('3306', env('DB_PORT'));
    }

    public function test_empty_value_with_a_comment_is_empty(): void
    {
        $this->load("DB_PASSWORD= # sem senha\nCOLOR=#fff\nTITLE=  Loja # nome");

        $this->assertSame('', env('DB_PASSWORD', 'padrão'));
        $this->assertSame('#fff', env('COLOR'));
        $this->assertSame('Loja', env('TITLE'));
    }

    public function test_special_words_become_php_values(): void
    {
        $this->load("A=true\nB=(false)\nC=null\nD=empty\nE=True\n");

        $this->assertTrue(env('A'));
        $this->assertFalse(env('B'));
        $this->assertNull(env('C', 'padrão'));
        $this->assertSame('', env('D'));
        $this->assertTrue(env('E'));
    }

    public function test_default_when_missing_or_without_file(): void
    {
        $this->load("DB_HOST=127.0.0.1\n");
        $this->assertSame('padrão', env('NAO_EXISTE', 'padrão'));

        unlink($this->dir . '/.env');
        env::load($this->dir);
        $this->assertSame('127.0.0.1', env('DB_HOST', '127.0.0.1'));
        $this->assertNull(env('DB_HOST'));
    }

    public function test_server_environment_wins_over_the_file(): void
    {
        $this->load("MUCRM_TEST_FROM_SERVER=do-arquivo\n");
        putenv('MUCRM_TEST_FROM_SERVER=do-servidor');

        $this->assertSame('do-servidor', env('MUCRM_TEST_FROM_SERVER'));
    }

    public function test_config_file_reads_the_env(): void
    {
        $this->load("DB_DATABASE=loja\nAPP_DEBUG=false\n");
        file_put_contents($this->dir . '/system.php', "<?php\nreturn ['debug' => env('APP_DEBUG', true), 'db' => env('DB_DATABASE', 'mucrm'), 'port' => env('DB_PORT', '3306')];\n");

        $config = require $this->dir . '/system.php';
        unlink($this->dir . '/system.php');

        $this->assertSame(['debug' => false, 'db' => 'loja', 'port' => '3306'], $config);
    }
}
