<?php

namespace MUCRM\Tests\support;

use MUCRM\engine\core\config;
use MUCRM\engine\support\s3_client;
use MUCRM\engine\support\storage;
use PHPUnit\Framework\TestCase;

/**
 * storage com disco S3 contra um S3 de verdade (MinIO, RustFS, R2...): nomes com
 * acento e espaço, arquivo grande em stream, link temporário aberto por HTTP,
 * link vencido, nome de download e credencial errada.
 *
 * Precisa de MUCRM_TEST_S3_ENDPOINT, _KEY, _SECRET e _BUCKET. Grava só em
 * mucrm-live/<aleatório>/ e apaga o que criou.
 */
class s3_live_test extends TestCase
{
    private mixed $storageConfig = null;

    private string $prefix = '';

    /** @var list<string> */
    private array $created = [];

    protected function setUp(): void
    {
        if (!getenv('MUCRM_TEST_S3_ENDPOINT')) {
            $this->markTestSkipped('Defina MUCRM_TEST_S3_ENDPOINT (e _KEY, _SECRET, _BUCKET) para testar com um S3 real.');
        }

        $this->storageConfig = config::get('storage');
        $this->prefix        = 'mucrm-live/' . bin2hex(random_bytes(4));

        config::set('storage', ['default' => 's3', 'disks' => ['s3' => $this->disk()]]);
        storage::flush();
    }

    protected function tearDown(): void
    {
        if ($this->prefix !== '') {
            foreach ($this->created as $path) {
                try {
                    storage::delete($path);
                } catch (\Throwable) {
                }
            }

            config::set('storage', $this->storageConfig);
            storage::flush();
        }

        parent::tearDown();
    }

    public function test_round_trip_with_awkward_names(): void
    {
        $names = [
            'contratos/2026/Contrato Social (versão final).pdf',
            'notas/ação+serviço #42.txt',
            'clientes/josé/çãõ ü 100%.csv',
            'vazio.txt',
        ];

        foreach ($names as $name) {
            $path     = $this->path($name);
            $contents = $name === 'vazio.txt' ? '' : "conteúdo de {$name}";

            $this->assertSame($path, storage::put($path, $contents));
            $this->assertTrue(storage::exists($path), "Não achou {$name} depois de gravar.");
            $this->assertSame($contents, storage::get($path), "Conteúdo de {$name} voltou diferente.");
        }

        $first = $this->path($names[0]);
        $this->assertTrue(storage::delete($first));
        $this->assertFalse(storage::exists($first));
        $this->assertNull(storage::get($first));
    }

    public function test_large_file_streams_without_changes(): void
    {
        // 3 MB: passa do limite em memória do php://temp (2 MB) e vai para o disco.
        $contents = random_bytes(3 * 1024 * 1024);
        $path     = $this->path('backups/banco.bin');

        storage::put($path, $contents);

        $stream = storage::read_stream($path);
        $this->assertIsResource($stream);
        $this->assertSame(hash('sha256', $contents), hash('sha256', (string) stream_get_contents($stream)));
        fclose($stream);

        $this->assertNull(storage::read_stream($this->path('nao-existe.bin')));
    }

    public function test_download_response_sends_the_file(): void
    {
        $path = $this->path('faturas/fatura 0042.pdf');
        storage::put($path, '%PDF-1.4 fatura');

        $response = storage::download($path, 'fatura-0042.pdf');

        ob_start();
        $response->send();
        $body = (string) ob_get_clean();

        $this->assertSame('%PDF-1.4 fatura', $body);
        $this->assertSame('15', $response->headers()['Content-Length']);
        $this->assertStringContainsString('fatura-0042.pdf', $response->headers()['Content-Disposition']);
    }

    public function test_temporary_url_opens_the_private_file(): void
    {
        $path = $this->path('relatórios/vendas março.csv');
        storage::put($path, "cliente;total\nAna;100\n");

        [$status, $body, $headers] = $this->http_get(storage::temporary_url($path, 5));
        $this->assertSame(200, $status);
        $this->assertSame("cliente;total\nAna;100\n", $body);

        [$status, , $headers] = $this->http_get(storage::temporary_url($path, 5, null, ['download' => 'vendas.csv']));
        $this->assertSame(200, $status);
        $this->assertStringContainsString('attachment', $headers['content-disposition'] ?? '');
        $this->assertStringContainsString('vendas.csv', $headers['content-disposition'] ?? '');
    }

    public function test_expired_or_tampered_link_is_refused(): void
    {
        $path = $this->path('privado/folha.pdf');
        storage::put($path, 'folha de pagamento');

        $client = new s3_client($this->disk());

        // Link de 60 s criado há 2 horas.
        $expired = $client->temporary_url($path, 60, [], time() - 7200);
        $this->assertSame(403, $this->http_get($expired)[0], 'O S3 aceitou um link vencido.');

        // Trocar o arquivo no link invalida a assinatura.
        $valid    = $client->temporary_url($path, 300);
        $tampered = str_replace('folha.pdf', 'outro.pdf', $valid);
        $this->assertSame(403, $this->http_get($tampered)[0], 'O S3 aceitou um link adulterado.');
    }

    public function test_wrong_secret_fails_loudly(): void
    {
        $client = new s3_client(['secret' => 'segredo-errado'] + $this->disk());

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('HTTP 403');

        $client->put($this->path('nunca.txt'), 'x');
    }

    // ─── Apoio ───────────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function disk(): array
    {
        return [
            'driver'   => 's3',
            'endpoint' => getenv('MUCRM_TEST_S3_ENDPOINT'),
            'key'      => getenv('MUCRM_TEST_S3_KEY'),
            'secret'   => getenv('MUCRM_TEST_S3_SECRET'),
            'bucket'   => getenv('MUCRM_TEST_S3_BUCKET'),
        ];
    }

    private function path(string $name): string
    {
        $path            = $this->prefix . '/' . $name;
        $this->created[] = $path;

        return $path;
    }

    /**
     * GET simples, como um navegador abrindo o link.
     *
     * @return array{0: int, 1: string, 2: array<string, string>}
     */
    private function http_get(string $url): array
    {
        $headers = [];
        $curl    = curl_init($url);

        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$headers): int {
                if (str_contains($line, ':')) {
                    [$name, $value]                     = explode(':', $line, 2);
                    $headers[strtolower(trim($name))] = trim($value);
                }

                return strlen($line);
            },
        ]);

        $body   = (string) curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);

        return [$status, $body, $headers];
    }
}
