<?php

namespace MUCRM\Tests\http;

use PHPUnit\Framework\TestCase;

/**
 * CORS e throttle de verdade: dois servidores embutidos (php -S) com a mesma raiz de
 * projeto, como dois servidores atrás de um balanceador dividindo o cache em disco.
 *
 * O critério do item: o preflight de origem permitida volta 204 com os cabeçalhos, a
 * origem de fora não recebe Access-Control-Allow-Origin, e a 61ª chamada volta 429,
 * qualquer que seja o servidor.
 */
class throttle_cors_server_test extends TestCase
{
    private string $root = '';

    /** @var list<resource> */
    private array $servers = [];

    /** @var list<int> */
    private array $ports = [];

    protected function setUp(): void
    {
        if (!function_exists('proc_open')) {
            $this->markTestSkipped('proc_open indisponível.');
        }

        // A janela de throttle:server_test é o dia (UTC): perto da virada, o teste espera passar.
        $toMidnight = 86400 - (time() % 86400);

        if ($toMidnight < 20) {
            sleep($toMidnight + 1);
        }

        $this->root = str_replace('\\', '/', sys_get_temp_dir()) . '/mucrm_throttle_' . bin2hex(random_bytes(4));
        mkdir($this->root . '/public', 0777, true);
        mkdir($this->root . '/storage/logs', 0777, true);
        mkdir($this->root . '/storage/framework/cache', 0777, true);

        $framework = str_replace('\\', '/', dirname(__DIR__, 2));

        file_put_contents($this->root . '/public/index.php', <<<PHP
<?php
require '{$framework}/vendor/autoload.php';

(new ReflectionProperty(\\MUCRM\\engine\\core\\kernel::class, 'base_path'))->setValue(null, '{$this->root}');
require_once '{$framework}/engine/core/helpers.php';

\\MUCRM\\engine\\core\\config::set('cors', [
    'paths'           => ['api/*'],
    'allowed_origins' => ['https://app.empresa.com.br'],
    'exposed_headers' => ['X-RateLimit-Remaining', 'Retry-After'],
]);

\\MUCRM\\engine\\http\\rate_limits::define('server_test', \\MUCRM\\engine\\http\\rate_limit::per_day(60));

// O mesmo que o kernel faz antes do roteador, e o middleware da rota.
if (\\MUCRM\\engine\\http\\cors::intercept()) {
    exit;
}

if (!(new \\MUCRM\\engine\\http\\middleware\\throttle())->handle('server_test')) {
    exit;
}

header('Content-Type: application/json');
echo json_encode(['ok' => true, 'port' => \$_SERVER['SERVER_PORT']]);
PHP);

        foreach ([0, 1] as $i) {
            $this->start_server();
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->servers as $server) {
            proc_terminate($server);
            proc_close($server);
        }

        $this->servers = [];

        if ($this->root !== '' && is_dir($this->root)) {
            $items = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );

            foreach ($items as $item) {
                $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
            }

            @rmdir($this->root);
        }
    }

    private function start_server(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port   = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        $null    = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
        $command = [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $this->root . '/public'];

        $this->servers[] = proc_open($command, [1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes);
        $this->ports[]   = $port;

        for ($i = 0; $i < 50; $i++) {
            $connection = @fsockopen('127.0.0.1', $port, $errno, $error, 0.1);

            if ($connection) {
                fclose($connection);

                return;
            }

            usleep(100000);
        }

        $this->fail('O servidor embutido não subiu.');
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function send(string $method, int $port, string $path, array $headers = []): array
    {
        $lines = [];

        foreach ($headers as $name => $value) {
            $lines[] = "{$name}: {$value}";
        }

        $context = stream_context_create(['http' => [
            'method'        => $method,
            'header'        => implode("\r\n", $lines),
            'ignore_errors' => true,
            'timeout'       => 10,
        ]]);

        // Os cabeçalhos vêm do stream: a variável $http_response_header é obsoleta no PHP 8.5.
        $stream = @fopen("http://127.0.0.1:{$port}{$path}", 'r', false, $context);
        $head   = [];
        $body   = '';

        if ($stream !== false) {
            $head = stream_get_meta_data($stream)['wrapper_data'] ?? [];
            $body = (string) stream_get_contents($stream);
            fclose($stream);
        }

        $status   = (int) (explode(' ', $head[0] ?? 'HTTP/1.1 0')[1] ?? 0);
        $received = [];

        foreach (array_slice($head, 1) as $line) {
            if (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $received[strtolower(trim($name))] = trim($value);
            }
        }

        return ['status' => $status, 'headers' => $received, 'body' => $body];
    }

    public function test_preflight_origins_and_limit_shared_by_two_servers(): void
    {
        $origin = ['Origin' => 'https://app.empresa.com.br', 'Accept' => 'application/json'];

        // Preflight de origem permitida: 204 com os cabeçalhos, sem chegar no handler.
        $preflight = $this->send('OPTIONS', $this->ports[0], '/api/pedidos', $origin + [
            'Access-Control-Request-Method'  => 'POST',
            'Access-Control-Request-Headers' => 'content-type, authorization',
        ]);

        $this->assertSame(204, $preflight['status']);
        $this->assertSame('', $preflight['body']);
        $this->assertSame('https://app.empresa.com.br', $preflight['headers']['access-control-allow-origin'] ?? null);
        $this->assertStringContainsString('POST', $preflight['headers']['access-control-allow-methods'] ?? '');
        $this->assertStringContainsString('Authorization', $preflight['headers']['access-control-allow-headers'] ?? '');
        $this->assertSame('600', $preflight['headers']['access-control-max-age'] ?? null);

        // Origem de fora: sem Access-Control-Allow-Origin.
        $foreign = $this->send('OPTIONS', $this->ports[1], '/api/pedidos', [
            'Origin'                        => 'https://site-de-fora.com',
            'Access-Control-Request-Method' => 'POST',
        ]);

        $this->assertSame(204, $foreign['status']);
        $this->assertArrayNotHasKey('access-control-allow-origin', $foreign['headers']);

        // 60 chamadas alternando os servidores: todas passam, e o restante é um só.
        for ($i = 1; $i <= 60; $i++) {
            $response = $this->send('GET', $this->ports[$i % 2], '/api/pedidos', $origin);

            $this->assertSame(200, $response['status'], "chamada {$i}: " . $response['body']);
            $this->assertSame((string) (60 - $i), $response['headers']['x-ratelimit-remaining'] ?? null, "chamada {$i}");
            $this->assertSame('https://app.empresa.com.br', $response['headers']['access-control-allow-origin'] ?? null);
        }

        // A 61ª, em qualquer um dos dois, volta 429.
        foreach ($this->ports as $port) {
            $blocked = $this->send('GET', $port, '/api/pedidos', $origin);

            $this->assertSame(429, $blocked['status']);
            $this->assertGreaterThan(0, (int) ($blocked['headers']['retry-after'] ?? 0));
            $this->assertSame('60', $blocked['headers']['x-ratelimit-limit'] ?? null);
            $this->assertSame('0', $blocked['headers']['x-ratelimit-remaining'] ?? null);
            $this->assertArrayHasKey('x-ratelimit-reset', $blocked['headers']);
            $this->assertStringContainsString('Muitas requisições', (string) (json_decode($blocked['body'], true)['message'] ?? ''));

            // Com o Allow-Origin, o front consegue ler o 429 e o Retry-After.
            $this->assertSame('https://app.empresa.com.br', $blocked['headers']['access-control-allow-origin'] ?? null);
        }

        // Sem Origin, não é CORS: nenhum cabeçalho Access-Control.
        $plain = $this->send('GET', $this->ports[0], '/api/pedidos');
        $this->assertArrayNotHasKey('access-control-allow-origin', $plain['headers']);
    }
}
