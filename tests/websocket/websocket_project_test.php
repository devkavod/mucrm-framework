<?php

namespace MUCRM\Tests\websocket;

use MUCRM\Tests\support\temp_project;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/browser_socket.php';
require_once __DIR__ . '/websocket_project.php';

/**
 * Tudo ligado como em produção, cada parte no seu processo: o site (php -S), o
 * php mucrm websocket:serve e os navegadores. O cliente JavaScript é o do framework,
 * rodando no Node (que traz WebSocket e fetch) com o token da API.
 */
class websocket_project_test extends TestCase
{
    private static string $root = '';

    private static int $sitePort = 0;

    private static int $socketPort = 0;

    /** @var resource|null */
    private static $site = null;

    /** @var resource|null */
    private static $server = null;

    /** @var list<browser_socket> */
    private array $sockets = [];

    /** @var list<string> */
    private array $jars = [];

    public static function setUpBeforeClass(): void
    {
        if (!function_exists('proc_open') || !function_exists('curl_init') || !extension_loaded('pdo_sqlite')) {
            return;
        }

        self::$sitePort   = self::free_port();
        self::$socketPort = self::free_port();
        self::$root       = temp_project::create('mucrm_wsproj_');

        // Por cima do básico: o bootstrap/app.php daqui abre o SQLite.
        foreach (websocket_project::files(self::$socketPort) as $file => $contents) {
            temp_project::write(self::$root, $file, $contents);
        }

        websocket_project::create_tables(new sqlite_as_mysql(self::$root . '/storage/banco.sqlite'));

        $router = str_replace('\\', '/', dirname(__DIR__, 2)) . '/resources/server.php';

        self::$site = self::process([PHP_BINARY, '-S', '127.0.0.1:' . self::$sitePort, '-t', self::$root . '/public', $router], 'site.log');
        self::wait_for_port(self::$sitePort, 'site.log');
        self::start_server();
    }

    public static function tearDownAfterClass(): void
    {
        foreach ([self::$site, self::$server] as $process) {
            if (is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
        }

        self::$site = self::$server = null;
        temp_project::remove(self::$root);
        self::$root = '';
    }

    protected function setUp(): void
    {
        if (self::$root === '') {
            $this->markTestSkipped('Precisa de proc_open, curl e pdo_sqlite.');
        }

        if (!is_resource(self::$server) || !proc_get_status(self::$server)['running']) {
            self::start_server();
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->sockets as $socket) {
            $socket->close();
        }

        foreach ($this->jars as $jar) {
            is_file($jar) && unlink($jar);
        }
    }

    private static function free_port(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port   = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        return $port;
    }

    /**
     * @param list<string> $command
     * @return resource
     */
    private static function process(array $command, string $log)
    {
        $file = ['file', self::$root . '/storage/logs/' . $log, 'a'];

        return proc_open($command, [1 => $file, 2 => $file], $pipes, self::$root, getenv());
    }

    private static function start_server(): void
    {
        self::$server = self::process([PHP_BINARY, self::$root . '/mucrm', 'websocket:serve'], 'websocket.log');
        self::wait_for_port(self::$socketPort, 'websocket.log');
    }

    private static function wait_for_port(int $port, string $log): void
    {
        for ($i = 0; $i < 100; $i++) {
            $connection = @fsockopen('127.0.0.1', $port, $errno, $error, 0.1);

            if ($connection) {
                fclose($connection);

                return;
            }

            usleep(50000);
        }

        self::fail("A porta {$port} não abriu:\n" . file_get_contents(self::$root . '/storage/logs/' . $log));
    }

    /** Um navegador com os próprios cookies. */
    private function jar(): string
    {
        return $this->jars[] = (string) tempnam(sys_get_temp_dir(), 'mucrm_ws');
    }

    /** @return array{status: int, body: string, json: mixed} */
    private function get(string $path, ?string $jar = null, array $headers = []): array
    {
        $curl = curl_init('http://127.0.0.1:' . self::$sitePort . $path);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_HTTPHEADER     => array_merge(['Accept: application/json'], $headers),
        ] + ($jar === null ? [] : [CURLOPT_COOKIEFILE => $jar, CURLOPT_COOKIEJAR => $jar]));

        $body   = (string) curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);

        return ['status' => $status, 'body' => $body, 'json' => json_decode($body, true)];
    }

    /** Pede o acesso ao site e conecta no endereço que ele deu. */
    private function connect(?string $jar, array $headers = []): browser_socket
    {
        $access = $this->get('/_websocket', $jar, $headers);
        $this->assertSame(200, $access['status'], $access['body']);
        $this->assertSame('ws://127.0.0.1:' . self::$socketPort . '/ws', $access['json']['url']);

        $socket = $this->sockets[] = new browser_socket('127.0.0.1:' . self::$socketPort, static fn () => usleep(2000));
        $this->assertStringStartsWith('HTTP/1.1 101 ', $socket->open($access['json']['token']));

        return $socket;
    }

    private function api_token(int $id): string
    {
        $token = 'mcrm_' . bin2hex(random_bytes(20));
        $pdo   = new sqlite_as_mysql(self::$root . '/storage/banco.sqlite');

        $pdo->prepare("INSERT INTO api_tokens (tokenable_type, tokenable_id, name, token, abilities, created_at) VALUES (?, ?, 'login', ?, '[\"*\"]', ?)")
            ->execute(['MUCRM\\shared\\models\\user', (string) $id, hash('sha256', $token), date('Y-m-d H:i:s')]);

        return $token;
    }

    public function test_notification_reaches_the_open_page(): void
    {
        $ana   = $this->jar();
        $bruno = $this->jar();
        $this->assertSame(200, $this->get('/entrar/15', $ana)['status']);
        $this->assertSame(200, $this->get('/entrar/16', $bruno)['status']);

        $anaPage   = $this->connect($ana);
        $brunoPage = $this->connect($bruno);
        $anaPhone  = $this->connect(null, ['Authorization: Bearer ' . $this->api_token(15)]);

        // O gerente dá baixa na fatura: a Ana recebe na página e no celular.
        $this->assertSame(['falhas' => []], $this->get('/pagar/15/1042')['json']);

        $expected = ['event' => 'notification', 'data' => ['message' => 'Fatura 1042 paga', 'url' => '/faturas/1042']];
        $this->assertSame($expected, $anaPage->message());
        $this->assertSame($expected, $anaPhone->message());
        $this->assertNull($brunoPage->message(0.3));

        $this->assertSame(['entregues' => 2], $this->get('/pedido/15/7')['json']);
        $this->assertSame(['event' => 'order.updated', 'data' => ['id' => 7]], $anaPage->message());
    }

    public function test_logout_stops_the_notifications(): void
    {
        $jar = $this->jar();
        $this->get('/entrar/15', $jar);
        $page = $this->connect($jar);

        $this->get('/sair', $jar);

        $this->assertSame(4001, $page->close_code());
        $this->assertSame(401, $this->get('/_websocket', $jar)['status']);
        $this->assertSame(['entregues' => 0], $this->get('/pedido/15/7')['json']);
    }

    public function test_api_logout_stops_the_notifications(): void
    {
        $headers = ['Authorization: Bearer ' . $this->api_token(16)];
        $phone   = $this->connect(null, $headers);

        $this->assertSame(200, $this->get('/api/sair', null, $headers)['status']);

        $this->assertSame(4001, $phone->close_code());
        $this->assertSame(401, $this->get('/_websocket', null, $headers)['status']);
    }

    public function test_jobs_restart_restarts_the_server_after_a_deploy(): void
    {
        $page = $this->connect(null, ['Authorization: Bearer ' . $this->api_token(15)]);

        [$code, $out] = temp_project::cli(self::$root, ['jobs:restart']);
        $this->assertSame(0, $code, $out);

        $this->assertSame(1012, $page->close_code(8));

        for ($i = 0; $i < 60 && proc_get_status(self::$server)['running']; $i++) {
            usleep(50000);
        }

        $this->assertFalse(proc_get_status(self::$server)['running'], 'o supervisor sobe outro com o código novo');
        $this->assertStringContainsString('websocket:serve stopped', (string) file_get_contents(self::$root . '/storage/logs/websocket.log'));
    }

    public function test_command_errors(): void
    {
        [$code, , $err] = temp_project::cli(self::$root, ['websocket:serve', '--porta=1']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Usage: php mucrm websocket:serve', $err);

        // Já tem um rodando nesta porta.
        [$code, $out, $err] = temp_project::cli(self::$root, ['websocket:serve']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('127.0.0.1:' . self::$socketPort, $out . $err);

        [, $out] = temp_project::cli(self::$root, ['help']);
        $this->assertStringContainsString('websocket:serve', $out);
    }

    public function test_javascript_client_with_the_api_token(): void
    {
        exec('node --version 2>&1', $version, $code);

        if ($code !== 0 || (int) ltrim($version[0] ?? '', 'v') < 22) {
            $this->markTestSkipped('Precisa do Node 22 ou mais novo (WebSocket de fábrica).');
        }

        $client = 'file:///' . ltrim(str_replace('\\', '/', dirname(__DIR__, 2)) . '/resources/js/websocket.js', '/');
        $site   = 'http://127.0.0.1:' . self::$sitePort;
        $token  = $this->api_token(15);

        // A página ouve, pede duas mensagens ao site, sai da conta e confere que parou.
        temp_project::write(self::$root, 'cliente.mjs', <<<JS
globalThis.window = globalThis
const { connectToApi, onMessage, onNotification } = await import('{$client}')

const received = []
const until = async (done) => {
    for (let i = 0; i < 200 && !done(); i++) await new Promise((resolve) => setTimeout(resolve, 50))
    return done()
}
const get = (path, headers = {}) => fetch('{$site}' + path, { headers: { Accept: 'application/json', ...headers } }).then((response) => response.json())

onNotification((notification) => received.push(notification.message))
const stop = onMessage('order.updated', (order) => received.push(order.id))
connectToApi('{$site}/', async () => '{$token}')

// Espera a conexão: o site diz quantas telas receberam.
let delivered = 0
for (let i = 0; i < 100 && delivered === 0; i++) {
    delivered = (await get('/pedido/15/7')).entregues
    if (delivered === 0) await new Promise((resolve) => setTimeout(resolve, 50))
}
await until(() => received.length === 1)
await get('/pagar/15/1042')
await until(() => received.length === 2)

stop()
await get('/pedido/15/8')
await get('/api/sair', { Authorization: 'Bearer {$token}' })
const left = await until(async () => true) && (await get('/pedido/15/9')).entregues

console.log(JSON.stringify({ received, delivered, left }))
process.exit(0)
JS);

        exec('node ' . escapeshellarg(self::$root . '/cliente.mjs') . ' 2>&1', $output, $code);

        $this->assertSame(0, $code, implode("\n", $output));
        $this->assertSame(['received' => [7, 'Fatura 1042 paga'], 'delivered' => 1, 'left' => 0], json_decode((string) end($output), true), implode("\n", $output));
    }

    public function test_view_in_plain_php(): void
    {
        $jar = $this->jar();
        $this->get('/entrar/15', $jar);

        preg_match('#src="([^"]+)"#', $this->get('/painel', $jar)['body'], $match);
        $this->assertStringStartsWith('http://127.0.0.1:' . self::$sitePort . '/_websocket/client.js?v=', $match[1] ?? '');

        $script = $this->get(substr($match[1], strlen('http://127.0.0.1:' . self::$sitePort)), $jar);
        $this->assertSame(200, $script['status']);
        $this->assertStringContainsString('start(new URL(', $script['body']);
    }
}
