<?php

namespace MUCRM\Tests\http;

use MUCRM\engine\core\config;
use MUCRM\engine\support\s3_client;
use MUCRM\engine\support\storage;
use MUCRM\engine\support\url_manager;
use MUCRM\engine\support\url_signer;
use PHPUnit\Framework\TestCase;

/**
 * Item 12 com servidor HTTP de verdade: dois php -S, o app (tests/http/fixtures/
 * download_app.php) e um S3 de mentira que confere a assinatura AWS V4
 * (fixtures/fake_s3.php).
 *
 * O critério do item: um CSV grande sai em stream com memória constante, um arquivo
 * privado do S3 abre por 10 minutos e depois volta 403, e uma URL assinada adulterada é
 * recusada.
 */
class download_server_test extends TestCase
{
    private const S3_KEY    = 'AKIATESTE';
    private const S3_SECRET = 'segredo-do-s3';
    private const APP_KEY   = 'chave-do-servidor-de-teste-0123456789';
    private const ROWS      = 300000;

    private string $root = '';

    /** @var list<resource> */
    private array $servers = [];

    private int $appPort = 0;
    private int $s3Port  = 0;

    protected function setUp(): void
    {
        if (!function_exists('proc_open') || !function_exists('curl_init') || !extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('proc_open, curl ou pdo_sqlite indisponível.');
        }

        $this->root = str_replace('\\', '/', sys_get_temp_dir()) . '/mucrm_download_srv_' . bin2hex(random_bytes(4));
        mkdir($this->root . '/files', 0777, true);
        mkdir($this->root . '/s3data', 0777, true);
        mkdir($this->root . '/storage/app/private', 0777, true);

        $framework = str_replace('\\', '/', dirname(__DIR__, 2));

        $env = [
            'MUCRM_FRAMEWORK' => $framework,
            'APP_ROOT'        => $this->root,
            'FAKE_S3_ROOT'    => $this->root . '/s3data',
            'FAKE_S3_KEY'     => self::S3_KEY,
            'FAKE_S3_SECRET'  => self::S3_SECRET,
        ];

        $this->s3Port          = $this->start_server($framework . '/tests/http/fixtures/fake_s3.php', $env);
        $env['FAKE_S3_PORT']   = (string) $this->s3Port;
        $this->appPort         = $this->start_server($framework . '/tests/http/fixtures/download_app.php', $env);

        // Este processo gera os links como o app: mesma chave, mesmo endereço, mesmo S3.
        config::set('system.app_key', self::APP_KEY);
        config::set('system.url', 'http://127.0.0.1:' . $this->appPort);
        config::set('storage.disks.private', ['driver' => 'local', 'root' => $this->root . '/storage/app/private']);
        config::set('storage.disks.s3', [
            'driver'   => 's3',
            'key'      => self::S3_KEY,
            'secret'   => self::S3_SECRET,
            'region'   => 'sa-east-1',
            'bucket'   => 'notas',
            'endpoint' => 'http://127.0.0.1:' . $this->s3Port,
        ]);
        url_manager::reset_cache();
        storage::flush();
    }

    protected function tearDown(): void
    {
        foreach ($this->servers as $server) {
            proc_terminate($server);
            proc_close($server);
        }

        $this->servers = [];

        config::set('system.app_key', '');
        config::set('system.url', '');
        config::set('storage.disks.private', null);
        config::set('storage.disks.s3', null);
        url_manager::reset_cache();
        storage::flush();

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

    /**
     * @param array<string, string> $env
     */
    private function start_server(string $router, array $env): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port   = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        $null    = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
        $command = [PHP_BINARY, '-d', 'memory_limit=256M', '-S', '127.0.0.1:' . $port, $router];

        // O ambiente inteiro vai junto: no Windows, sem SystemRoot o socket não abre.
        $this->servers[] = proc_open($command, [1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes, $this->root, getenv() + $env);

        for ($i = 0; $i < 50; $i++) {
            $connection = @fsockopen('127.0.0.1', $port, $errno, $error, 0.1);

            if ($connection) {
                fclose($connection);

                return $port;
            }

            usleep(100000);
        }

        $this->fail('O servidor embutido não subiu.');
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function http(string $url, array $headers = [], string $method = 'GET'): array
    {
        $received = [];
        $lines    = [];

        foreach ($headers as $name => $value) {
            $lines[] = "{$name}: {$value}";
        }

        $curl = curl_init($url);

        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_NOBODY         => $method === 'HEAD',
            CURLOPT_HTTPHEADER     => $lines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 120,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$received): int {
                if (str_contains($line, ':')) {
                    [$name, $value]                      = explode(':', $line, 2);
                    $received[strtolower(trim($name))] = trim($value);
                }

                return strlen($line);
            },
        ]);

        $body   = (string) curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);

        return ['status' => $status, 'headers' => $received, 'body' => $body];
    }

    private function app(string $path, array $headers = [], string $method = 'GET'): array
    {
        return $this->http('http://127.0.0.1:' . $this->appPort . $path, $headers, $method);
    }

    // ─── download com Range ─────────────────────────────────────────────────

    public function test_download_with_range_resume_head_and_416(): void
    {
        $bytes = random_bytes(5 * 1024 * 1024 + 123);
        file_put_contents($this->root . '/files/backup.bin', $bytes);

        $full = $this->app('/backup.bin');

        $this->assertSame(200, $full['status']);
        $this->assertSame(sha1($bytes), sha1($full['body']));
        $this->assertSame((string) strlen($bytes), $full['headers']['content-length']);
        $this->assertSame("attachment; filename=\"backup-marco.bin\"; filename*=UTF-8''backup-mar%C3%A7o.bin", $full['headers']['content-disposition']);
        $this->assertSame('bytes', $full['headers']['accept-ranges']);

        // Download parado no meio: o navegador pede o resto.
        $part = $this->app('/backup.bin', ['Range' => 'bytes=3000000-']);

        $this->assertSame(206, $part['status']);
        $this->assertSame('bytes 3000000-' . (strlen($bytes) - 1) . '/' . strlen($bytes), $part['headers']['content-range']);
        $this->assertSame(substr($bytes, 3000000), $part['body']);

        $tail = $this->app('/backup.bin', ['Range' => 'bytes=-1000']);
        $this->assertSame(substr($bytes, -1000), $tail['body']);

        $head = $this->app('/backup.bin', [], 'HEAD');
        $this->assertSame(200, $head['status']);
        $this->assertSame('', $head['body']);
        $this->assertSame((string) strlen($bytes), $head['headers']['content-length']);

        $bad = $this->app('/backup.bin', ['Range' => 'bytes=99999999-']);
        $this->assertSame(416, $bad['status']);
        $this->assertSame('bytes */' . strlen($bytes), $bad['headers']['content-range']);
        $this->assertSame('', $bad['body']);
    }

    // ─── CSV grande em stream ───────────────────────────────────────────────

    public function test_large_csv_streams_with_constant_memory(): void
    {
        $pdo = new \PDO('sqlite:' . $this->root . '/report.sqlite');
        $pdo->exec('CREATE TABLE invoices (id INTEGER PRIMARY KEY, number TEXT, customer TEXT, total TEXT)');
        $pdo->exec('WITH RECURSIVE n(x) AS (SELECT 1 UNION ALL SELECT x + 1 FROM n WHERE x < ' . self::ROWS . ") INSERT INTO invoices (id, number, customer, total) SELECT x, 'F-2026-' || x, 'Cliente atacadista número ' || (x % 997), (x % 5000) || ',90' FROM n");
        $pdo = null;

        $this->app('/baseline');
        $csv = $this->app('/report.csv');

        $this->assertSame(200, $csv['status']);
        $this->assertSame('text/csv; charset=UTF-8', $csv['headers']['content-type']);
        $this->assertSame('attachment; filename="faturas-2026.csv"', $csv['headers']['content-disposition']);
        $this->assertSame('no', $csv['headers']['x-accel-buffering']);
        $this->assertArrayNotHasKey('content-length', $csv['headers'], 'stream não sabe o tamanho antes');

        $lines = explode("\r\n", rtrim($csv['body'], "\r\n"));

        $this->assertCount(self::ROWS + 1, $lines);
        $this->assertSame("\xEF\xBB\xBFNúmero;Cliente;Total", $lines[0]);
        $this->assertSame('F-2026-1;"Cliente atacadista número 1";1,90', $lines[1]);
        $this->assertSame('F-2026-' . self::ROWS . ';"Cliente atacadista número ' . (self::ROWS % 997) . '";' . (self::ROWS % 5000) . ',90', $lines[self::ROWS]);

        $baseline = (int) file_get_contents($this->root . '/peak-baseline.txt');
        $peak     = (int) file_get_contents($this->root . '/peak-report.txt');
        $size     = strlen($csv['body']);

        $this->assertGreaterThan(12 * 1024 * 1024, $size);
        // O CSV inteiro passaria de 12 MB (e as linhas como objetos, de 150 MB); em stream
        // fica num bloco do lazy_by_id.
        $this->assertLessThan(6 * 1024 * 1024, $peak - $baseline, "pico de memória {$peak} contra {$baseline} sem relatório");
    }

    // ─── S3: download e link pré-assinado ───────────────────────────────────

    public function test_s3_download_goes_through_a_temp_file(): void
    {
        $bytes = random_bytes(6 * 1024 * 1024);

        storage::put('relatorios/anual.bin', $bytes, 's3');

        $this->assertTrue(storage::exists('relatorios/anual.bin', 's3'));

        $stream = storage::read_stream('relatorios/anual.bin', 's3');
        $this->assertSame(sha1($bytes), sha1((string) stream_get_contents($stream)));
        fclose($stream);

        $this->assertNull(storage::read_stream('relatorios/nao-existe.bin', 's3'));

        $this->app('/baseline');
        $download = $this->app('/s3-download');

        $this->assertSame(200, $download['status']);
        $this->assertSame(sha1($bytes), sha1($download['body']));
        $this->assertSame((string) strlen($bytes), $download['headers']['content-length']);
        $this->assertSame("attachment; filename=\"Relatorio anual.bin\"; filename*=UTF-8''Relat%C3%B3rio%20anual.bin", $download['headers']['content-disposition']);

        // 6 MB de objeto: o php://temp guarda 2 MB na memória e o resto em disco.
        $baseline = (int) file_get_contents($this->root . '/peak-baseline.txt');
        $peak     = (int) file_get_contents($this->root . '/peak-s3.txt');
        $this->assertLessThan(4 * 1024 * 1024, $peak - $baseline, 'o objeto do S3 não pode ficar inteiro na memória');
    }

    public function test_private_s3_file_opens_for_ten_minutes_then_403(): void
    {
        storage::put('notas/2026/0042.pdf', '%PDF-1.4 nota 42 do Mercado Sol', 's3');

        $client = new s3_client(config('storage.disks.s3'));

        // Sem assinatura o bucket privado recusa.
        $this->assertSame(403, $this->http('http://127.0.0.1:' . $this->s3Port . '/notas/notas/2026/0042.pdf')['status']);

        // Link de 10 minutos gerado há 5: abre.
        $fresh = $this->http($client->temporary_url('notas/2026/0042.pdf', 600, [], time() - 300));
        $this->assertSame(200, $fresh['status']);
        $this->assertSame('%PDF-1.4 nota 42 do Mercado Sol', $fresh['body']);

        // O mesmo link 10 minutos e 1 segundo depois: 403.
        $old = $this->http($client->temporary_url('notas/2026/0042.pdf', 600, [], time() - 601));
        $this->assertSame(403, $old['status']);
        $this->assertStringContainsString('Request has expired', $old['body']);

        // storage::temporary_url com nome de download.
        $named = $this->http(storage::temporary_url('notas/2026/0042.pdf', 10, 's3', ['download' => 'Nota fiscal 0042.pdf']));
        $this->assertSame(200, $named['status']);
        $this->assertSame('attachment; filename="Nota fiscal 0042.pdf"', $named['headers']['content-disposition']);

        // Link adulterado (outro arquivo, prazo esticado): a assinatura não confere.
        $url = storage::temporary_url('notas/2026/0042.pdf', 10, 's3');
        $this->assertSame(403, $this->http(str_replace('0042.pdf', '0043.pdf', $url))['status']);
        $this->assertSame(403, $this->http(str_replace('X-Amz-Expires=600', 'X-Amz-Expires=604800', $url))['status']);
    }

    // ─── disco local: link temporário servido pelo app ──────────────────────

    public function test_local_temporary_url_served_by_the_app(): void
    {
        storage::put('contratos/0042.pdf', '%PDF-1.4 contrato 0042', 'private');

        $url = storage::temporary_url('contratos/0042.pdf', 10, 'private');

        $this->assertStringStartsWith('http://127.0.0.1:' . $this->appPort . '/_files/private/contratos/0042.pdf?expires=', $url);

        $open = $this->http($url);
        $this->assertSame(200, $open['status']);
        $this->assertSame('%PDF-1.4 contrato 0042', $open['body']);
        $this->assertSame('application/pdf', $open['headers']['content-type']);
        $this->assertSame('inline; filename="0042.pdf"', $open['headers']['content-disposition']);

        $part = $this->http($url, ['Range' => 'bytes=0-7']);
        $this->assertSame(206, $part['status']);
        $this->assertSame('%PDF-1.4', $part['body']);

        $expired = $this->http(url_signer::sign(explode('?', $url)[0], new \DateTimeImmutable('-1 second')));
        $this->assertSame(403, $expired['status']);
        $this->assertSame('Link inválido ou expirado.', $expired['body']);

        $this->assertSame(403, $this->http(str_replace('0042.pdf?', '0043.pdf?', $url))['status']);
        $this->assertSame(403, $this->http('http://127.0.0.1:' . $this->appPort . '/_files/private/contratos/0042.pdf')['status']);
    }

    // ─── rota com middleware signed ─────────────────────────────────────────

    public function test_signed_route_refuses_tampered_and_expired_links(): void
    {
        $url = url_signer::sign('http://127.0.0.1:' . $this->appPort . '/pedidos/42/aprovar?por=email', 60);

        $ok = $this->http($url);
        $this->assertSame(200, $ok['status']);
        $this->assertSame('Pedido 42 aprovado.', $ok['body']);

        $tampered = $this->http(str_replace('/42/', '/43/', $url), ['Accept' => 'application/json']);
        $this->assertSame(403, $tampered['status']);
        $this->assertSame('{"message":"Link inválido."}', $tampered['body']);

        $this->assertSame(403, $this->http($url . '&admin=1', ['Accept' => 'application/json'])['status']);

        $expired = $this->http(url_signer::sign('http://127.0.0.1:' . $this->appPort . '/pedidos/42/aprovar', new \DateTimeImmutable('-1 minute')), ['Accept' => 'application/json']);
        $this->assertSame(403, $expired['status']);
        $this->assertSame('{"message":"Este link expirou."}', $expired['body']);

        $this->assertSame(403, $this->http('http://127.0.0.1:' . $this->appPort . '/pedidos/42/aprovar', ['Accept' => 'application/json'])['status']);
    }
}
