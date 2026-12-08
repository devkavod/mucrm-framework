<?php

namespace MUCRM\Tests\console;

use PHPUnit\Framework\TestCase;

/**
 * O roteador do "php mucrm serve" (resources/server.php) faz o mesmo que o .htaccess de
 * public/: arquivo e pasta com index.php são entregues direto; o resto vai para o index.php.
 */
class serve_router_test extends TestCase
{
    private string $public = '';

    /** @var resource|null */
    private $server = null;

    private int $port = 0;

    protected function setUp(): void
    {
        if (!function_exists('proc_open')) {
            $this->markTestSkipped('proc_open indisponível.');
        }

        $this->public = sys_get_temp_dir() . '/mucrm_serve_' . bin2hex(random_bytes(4));
        mkdir($this->public . '/install', 0777, true);
        mkdir($this->public . '/images', 0777, true);

        file_put_contents($this->public . '/index.php', '<?php echo "APP:" . $_SERVER["REQUEST_URI"];');
        file_put_contents($this->public . '/install/index.php', '<?php echo "INSTALADOR";');
        file_put_contents($this->public . '/images/logo.png', 'PNG');

        // Porta livre: o sistema escolhe uma e o socket é fechado logo em seguida.
        $socket     = stream_socket_server('tcp://127.0.0.1:0');
        $this->port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        $router  = dirname(__DIR__, 2) . '/resources/server.php';
        $command = [PHP_BINARY, '-S', '127.0.0.1:' . $this->port, '-t', $this->public, $router];
        $null    = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';

        $this->server = proc_open($command, [1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes);

        // Espera o servidor aceitar conexões (até 5 segundos).
        for ($i = 0; $i < 50; $i++) {
            $connection = @fsockopen('127.0.0.1', $this->port, $errno, $error, 0.1);

            if ($connection) {
                fclose($connection);

                return;
            }

            usleep(100000);
        }

        $this->fail('O servidor embutido não subiu.');
    }

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }

        foreach (['install/index.php', 'images/logo.png', 'index.php'] as $file) {
            @unlink($this->public . '/' . $file);
        }

        @rmdir($this->public . '/install');
        @rmdir($this->public . '/images');
        @rmdir($this->public);
    }

    private function get(string $path): string
    {
        return (string) @file_get_contents('http://127.0.0.1:' . $this->port . $path);
    }

    public function test_routes_go_to_the_app(): void
    {
        $this->assertSame('APP:/', $this->get('/'));
        $this->assertSame('APP:/produtos/camisa', $this->get('/produtos/camisa'));
    }

    public function test_existing_files_are_served_directly(): void
    {
        $this->assertSame('PNG', $this->get('/images/logo.png'));
    }

    public function test_folder_with_index_php_is_served_like_apache(): void
    {
        $this->assertSame('INSTALADOR', $this->get('/install/'));
        $this->assertSame('INSTALADOR', $this->get('/install/index.php'));
    }

    public function test_folder_without_index_goes_to_the_app(): void
    {
        $this->assertSame('APP:/images', $this->get('/images'));
    }
}
