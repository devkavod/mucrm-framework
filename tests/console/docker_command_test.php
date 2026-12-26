<?php

namespace MUCRM\Tests\console;

use MUCRM\engine\console\docker_command;
use MUCRM\engine\core\config;

/** docker --publish-only: o compose gerado e a senha do banco no .env. */
class docker_command_test extends console_case
{
    private mixed $driver = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->driver = config::get('system.database.default');
    }

    protected function tearDown(): void
    {
        config::set('system.database.default', $this->driver);
        parent::tearDown();
    }

    private function publish(string $driver, string $env): string
    {
        config::set('system.database.default', $driver);
        $this->put('.env', $env);

        [$code, $output] = $this->run_command(docker_command::class, 'docker', '--publish-only');
        $this->assertSame(0, $code, $output);

        return str_replace("\r\n", "\n", $this->read('docker-compose.yml'));
    }

    public function test_mysql_with_root_does_not_create_the_root_user(): void
    {
        $compose = $this->publish('mysql', "DB_USERNAME=root\r\nDB_PASSWORD=abc\r\n");

        $this->assertStringNotContainsString('MYSQL_USER', $compose);
        $this->assertStringNotContainsString('MYSQL_PASSWORD', $compose);
        $this->assertStringContainsString("      MYSQL_ROOT_PASSWORD: \"\${DB_PASSWORD:-secret}\"\n      MYSQL_DATABASE:", $compose);
        $this->assertStringContainsString("DB_PASSWORD=abc\r\n", $this->read('.env'));
    }

    public function test_mysql_with_another_user_keeps_it(): void
    {
        $compose = $this->publish('mysql', "DB_USERNAME=loja\nDB_PASSWORD=abc\n");

        $this->assertStringContainsString('MYSQL_USER: "${DB_USERNAME:-mucrm}"', $compose);
        $this->assertStringContainsString('MYSQL_PASSWORD:', $compose);
    }

    public function test_empty_password_is_generated_once(): void
    {
        foreach (['mysql', 'pgsql', 'sqlsrv'] as $driver) {
            @unlink(base_path('docker-compose.yml'));
            $this->publish($driver, "DB_USERNAME=sa\r\nDB_PASSWORD=\r\nMAIL_HOST=x\r\n");
            $env = $this->read('.env');

            $this->assertMatchesRegularExpression('/^DB_USERNAME=sa\r\nDB_PASSWORD=Mucrm_[0-9a-f]{16}1\r\nMAIL_HOST=x\r\n/', $env);
        }

        // Com o compose já criado, o banco já tem a senha dele: o .env não muda.
        $this->publish('sqlsrv', "DB_PASSWORD=\nREDIS_HOST=127.0.0.1\nREDIS_PORT=6379\n");
        $this->assertSame("DB_PASSWORD=\nREDIS_HOST=127.0.0.1\nREDIS_PORT=6379\n", $this->read('.env'));
    }
}
