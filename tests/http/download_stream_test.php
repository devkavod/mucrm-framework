<?php

namespace MUCRM\Tests\http;

use MUCRM\engine\core\config;
use MUCRM\engine\eloquent\builder;
use MUCRM\engine\eloquent\container;
use MUCRM\engine\foundation\temporary_files;
use MUCRM\engine\http\file_response;
use MUCRM\engine\http\middleware\middleware_registry;
use MUCRM\engine\http\middleware\signed;
use MUCRM\engine\http\streamed_response;
use MUCRM\engine\router\router;
use MUCRM\engine\support\aws_signature;
use MUCRM\engine\support\request;
use MUCRM\engine\support\responder;
use MUCRM\engine\support\s3_client;
use MUCRM\engine\support\storage;
use MUCRM\engine\support\url_manager;
use MUCRM\engine\support\url_signer;
use MUCRM\Tests\support\fake_pdo;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

enum invoice_status: string
{
    case paid    = 'paga';
    case pending = 'pendente';
}

/**
 * Item 12: download, stream (CSV linha a linha), URL assinada e link temporário do
 * storage. A parte com servidor HTTP de verdade (Range, memória do CSV, S3 pré-assinado
 * vencendo) está em download_server_test.
 */
class download_stream_test extends TestCase
{
    private string $dir = '';

    /** @var array<string, mixed> */
    private array $serverBackup = [];

    protected function setUp(): void
    {
        $this->serverBackup = $_SERVER;
        $this->dir          = str_replace('\\', '/', sys_get_temp_dir()) . '/mucrm_download_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);

        config::set('system.app_key', 'chave-de-teste-download-0123456789');
        config::set('system.url', 'https://erp.empresa.com.br');
        config::set('storage.disks.private', ['driver' => 'local', 'root' => $this->dir . '/private']);
        url_manager::reset_cache();
        storage::flush();
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->serverBackup;

        config::set('system.app_key', '');
        config::set('system.url', '');
        config::set('storage.disks.private', null);
        config::set('storage.disks.files_s3', null);
        url_manager::reset_cache();
        storage::flush();

        $this->remove($this->dir);
    }

    private function remove(string $path): void
    {
        if (is_file($path)) {
            unlink($path);

            return;
        }

        if (!is_dir($path)) {
            return;
        }

        foreach (scandir($path) ?: [] as $item) {
            if ($item !== '.' && $item !== '..') {
                $this->remove($path . '/' . $item);
            }
        }

        rmdir($path);
    }

    private function file(string $name, string $contents): string
    {
        $path = $this->dir . '/' . $name;
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, $contents);

        return $path;
    }

    private function capture(callable $callback): string
    {
        ob_start();

        try {
            $callback();
        } finally {
            $output = (string) ob_get_clean();
        }

        return $output;
    }

    // ─── Content-Disposition ────────────────────────────────────────────────

    public function test_disposition_keeps_ascii_names_simple(): void
    {
        $this->assertSame('attachment; filename="fatura-0042.pdf"', file_response::disposition('attachment', 'fatura-0042.pdf'));
        $this->assertSame('inline; filename="contrato social.pdf"', file_response::disposition('inline', 'contrato social.pdf'));
    }

    public function test_disposition_adds_utf8_name_with_ascii_fallback(): void
    {
        $this->assertSame(
            "attachment; filename=\"Relatorio de marco - Sao Paulo.csv\"; filename*=UTF-8''Relat%C3%B3rio%20de%20mar%C3%A7o%20-%20S%C3%A3o%20Paulo.csv",
            file_response::disposition('attachment', 'Relatório de março - São Paulo.csv')
        );
    }

    public function test_disposition_cannot_inject_headers_or_paths(): void
    {
        $header = file_response::disposition('attachment', "nota\r\nSet-Cookie: x=1\"../../etc/passwd\\.pdf");

        $this->assertStringNotContainsString("\r", $header);
        $this->assertStringNotContainsString("\n", $header);
        $this->assertStringNotContainsString('/', explode('filename*=', $header)[0]);
        $this->assertSame('attachment; filename="notaSet-Cookie: x=1....etcpasswd.pdf"', $header);
        $this->assertSame('attachment', file_response::disposition('attachment', "\r\n\"/"));
    }

    public function test_disposition_never_leaves_percent_in_the_ascii_name(): void
    {
        $header = file_response::disposition('attachment', 'desconto 10% março.pdf');

        $this->assertStringStartsWith('attachment; filename="desconto 10_ marco.pdf"', $header);
        $this->assertStringEndsWith("filename*=UTF-8''desconto%2010%25%20mar%C3%A7o.pdf", $header);
    }

    // ─── Range ──────────────────────────────────────────────────────────────

    public static function ranges(): array
    {
        return [
            'sem cabeçalho'          => ['', 1000, null],
            'início e fim'           => ['bytes=0-99', 1000, [0, 99]],
            'meio'                   => ['bytes=500-599', 1000, [500, 599]],
            'até o fim'              => ['bytes=900-', 1000, [900, 999]],
            'fim além do arquivo'    => ['bytes=900-5000', 1000, [900, 999]],
            'últimos 100'            => ['bytes=-100', 1000, [900, 999]],
            'sufixo maior que tudo'  => ['bytes=-5000', 1000, [0, 999]],
            'maiúsculas e espaços'   => ['BYTES= 10 - 19 ', 1000, [10, 19]],
            'início fora'            => ['bytes=1000-', 1000, false],
            'início depois do fim'   => ['bytes=50-10', 1000, false],
            'sufixo zero'            => ['bytes=-0', 1000, false],
            'arquivo vazio'          => ['bytes=0-10', 0, false],
            'só traço'               => ['bytes=-', 1000, null],
            'vários intervalos'      => ['bytes=0-10,20-30', 1000, null],
            'outra unidade'          => ['items=0-10', 1000, null],
            'lixo'                   => ['bytes=abc', 1000, null],
        ];
    }

    #[DataProvider('ranges')]
    public function test_range_header_parsing(string $header, int $size, array|false|null $expected): void
    {
        $this->assertSame($expected, file_response::range($header, $size));
    }

    // ─── file_response ──────────────────────────────────────────────────────

    public function test_download_headers_for_the_whole_file(): void
    {
        $path     = $this->file('notas/0042.pdf', '%PDF-1.4 ' . str_repeat('x', 991));
        $response = (new responder())->download($path, 'nota-0042.pdf');
        $plan     = $response->prepare([]);

        $this->assertSame(200, $plan['status']);
        $this->assertSame(0, $plan['start']);
        $this->assertSame(1000, $plan['length']);
        $this->assertSame('application/pdf', $plan['headers']['Content-Type']);
        $this->assertSame('attachment; filename="nota-0042.pdf"', $plan['headers']['Content-Disposition']);
        $this->assertSame('1000', $plan['headers']['Content-Length']);
        $this->assertSame('bytes', $plan['headers']['Accept-Ranges']);
        $this->assertSame('nosniff', $plan['headers']['X-Content-Type-Options']);
        $this->assertStringStartsWith('private', $plan['headers']['Cache-Control']);
        $this->assertMatchesRegularExpression('/^"[0-9a-f]+-3e8"$/', $plan['headers']['ETag']);
        $this->assertArrayNotHasKey('Content-Range', $plan['headers']);
    }

    public function test_file_opens_inline_and_uses_the_file_name_by_default(): void
    {
        $path = $this->file('logo empresa.png', "\x89PNG\r\n\x1a\n" . str_repeat("\0", 20));
        $plan = (new responder())->file($path)->prepare([]);

        $this->assertSame('inline; filename="logo empresa.png"', $plan['headers']['Content-Disposition']);
        $this->assertSame('image/png', $plan['headers']['Content-Type']);
    }

    public function test_range_request_returns_206_with_the_exact_bytes(): void
    {
        $bytes    = random_bytes(300000);
        $path     = $this->file('backup.bin', $bytes);
        $response = new file_response($path);

        $plan = $response->prepare(['HTTP_RANGE' => 'bytes=100000-199999']);

        $this->assertSame(206, $plan['status']);
        $this->assertSame('bytes 100000-199999/300000', $plan['headers']['Content-Range']);
        $this->assertSame('100000', $plan['headers']['Content-Length']);

        $out = $this->capture(fn () => $response->send_bytes($plan['start'], $plan['length']));

        $this->assertSame(substr($bytes, 100000, 100000), $out);
    }

    public function test_unsatisfiable_range_returns_416_without_body(): void
    {
        $path = $this->file('pequeno.txt', 'abc');
        $plan = (new file_response($path))->prepare(['HTTP_RANGE' => 'bytes=10-20']);

        $this->assertSame(416, $plan['status']);
        $this->assertSame('bytes */3', $plan['headers']['Content-Range']);
        $this->assertSame('0', $plan['headers']['Content-Length']);
        $this->assertSame(0, $plan['length']);
    }

    public function test_if_range_with_another_version_sends_the_whole_file(): void
    {
        $path     = $this->file('relatorio.csv', str_repeat('a', 500));
        $response = new file_response($path);
        $etag     = $response->prepare([])['headers']['ETag'];

        $same  = $response->prepare(['HTTP_RANGE' => 'bytes=0-9', 'HTTP_IF_RANGE' => $etag]);
        $other = $response->prepare(['HTTP_RANGE' => 'bytes=0-9', 'HTTP_IF_RANGE' => '"outra-versao"']);

        $this->assertSame(206, $same['status']);
        $this->assertSame(200, $other['status']);
        $this->assertSame('500', $other['headers']['Content-Length']);
    }

    public function test_send_streams_the_whole_binary_file(): void
    {
        $bytes = random_bytes(1024 * 1024 + 17);
        $path  = $this->file('anexo.bin', $bytes);

        $out = $this->capture(fn () => (new file_response($path))->send());

        $this->assertSame(strlen($bytes), strlen($out));
        $this->assertSame(sha1($bytes), sha1($out));
    }

    public function test_head_request_sends_no_body(): void
    {
        $path                      = $this->file('nota.pdf', '%PDF-1.4 conteúdo');
        $_SERVER['REQUEST_METHOD'] = 'HEAD';

        $this->assertSame('', $this->capture(fn () => (new file_response($path))->send()));
    }

    public function test_extra_headers_and_status_from_the_responder_win(): void
    {
        $path = $this->file('nota.xml', '<nfe/>');
        $plan = (new responder())->header('Cache-Control', 'no-store')->download($path, 'nfe.xml', ['X-Nota' => '42'])->prepare([]);

        $this->assertSame('no-store', $plan['headers']['Cache-Control']);
        $this->assertSame('42', $plan['headers']['X-Nota']);
        $this->assertSame('application/xml; charset=UTF-8', $plan['headers']['Content-Type']);
    }

    public function test_unknown_extension_detects_the_type_from_the_contents(): void
    {
        $path = $this->file('arquivo_sem_extensao', '%PDF-1.4' . "\n" . str_repeat('0', 100));

        $this->assertSame('application/pdf', (new file_response($path))->prepare([])['headers']['Content-Type']);
        $this->assertSame('application/octet-stream', file_response::mime_for('dados.desconhecido'));
        $this->assertSame('text/csv; charset=UTF-8', file_response::mime_for('vendas.csv'));
    }

    public function test_missing_file_and_bad_disposition_throw(): void
    {
        try {
            new file_response($this->dir . '/nao-existe.pdf');
            $this->fail('arquivo inexistente deveria lançar');
        } catch (\RuntimeException $e) {
            $this->assertSame('Arquivo para download não encontrado: nao-existe.pdf.', $e->getMessage());
            $this->assertStringNotContainsString($this->dir, $e->getMessage(), 'a mensagem não mostra o caminho do servidor');
        }

        $this->expectException(\InvalidArgumentException::class);
        new file_response($this->file('a.txt', 'a'), null, [], 'download');
    }

    // ─── stream e CSV ───────────────────────────────────────────────────────

    public function test_stream_runs_the_callback_and_sets_headers(): void
    {
        $response = (new responder())->stream(function () {
            echo "linha 1\n";
            echo "linha 2\n";
        }, 'pedidos.txt');

        $headers = $response->headers();

        $this->assertSame('text/plain; charset=UTF-8', $headers['Content-Type']);
        $this->assertSame('attachment; filename="pedidos.txt"', $headers['Content-Disposition']);
        $this->assertSame('no', $headers['X-Accel-Buffering']);
        $this->assertSame("linha 1\nlinha 2\n", $this->capture(fn () => $response->send()));
    }

    public function test_stream_without_name_is_shown_in_the_browser(): void
    {
        $response = new streamed_response(fn () => print('ok'));

        $this->assertArrayNotHasKey('Content-Disposition', $response->headers());
        $this->assertSame('text/html; charset=UTF-8', $response->headers()['Content-Type']);
        $this->assertNull($response->name());
        $this->assertSame(200, (new responder())->status(200)->stream(fn () => null)->status());
        $this->assertSame(202, (new responder())->status(202)->stream(fn () => null)->status());
    }

    public function test_stream_head_request_does_not_run_the_callback(): void
    {
        $ran                       = false;
        $_SERVER['REQUEST_METHOD'] = 'HEAD';

        $out = $this->capture(fn () => (new streamed_response(function () use (&$ran) {
            $ran = true;
            echo 'corpo';
        }))->send());

        $this->assertSame('', $out);
        $this->assertFalse($ran);
    }

    public function test_csv_with_labels_quotes_and_crlf(): void
    {
        $rows = [
            ['number' => 'F-0001', 'customer' => 'Mercado Sol, Ltda', 'total' => '1500.00', 'note' => "Entrega \"urgente\"\nportaria 2"],
            ['number' => 'F-0002', 'customer' => 'Padaria Lua', 'total' => '89.90', 'note' => ''],
        ];

        $response = (new responder())->csv($rows, 'faturas.csv', ['number' => 'Número', 'customer' => 'Cliente', 'total' => 'Total', 'note' => 'Observação']);

        $this->assertSame('text/csv; charset=UTF-8', $response->headers()['Content-Type']);
        $this->assertSame('attachment; filename="faturas.csv"', $response->headers()['Content-Disposition']);
        $this->assertSame(
            "Número,Cliente,Total,Observação\r\n"
            . "F-0001,\"Mercado Sol, Ltda\",1500.00,\"Entrega \"\"urgente\"\"\nportaria 2\"\r\n"
            . "F-0002,\"Padaria Lua\",89.90,\r\n",
            $this->capture(fn () => $response->send())
        );
    }

    public function test_csv_for_excel_in_portuguese(): void
    {
        $out = $this->capture(fn () => (new responder())->csv(
            [['name' => 'José', 'total' => '1.234,56']],
            'clientes.csv',
            ['name' => 'Nome', 'total' => 'Total'],
            ['delimiter' => ';', 'bom' => true]
        )->send());

        // Com ';' a vírgula decimal não precisa de aspas.
        $this->assertSame("\xEF\xBB\xBFNome;Total\r\nJosé;1.234,56\r\n", $out);
    }

    public function test_csv_without_columns_uses_the_keys_of_the_first_row(): void
    {
        $out = $this->capture(fn () => streamed_response::csv([
            ['id' => 1, 'name' => 'Ana'],
            ['id' => 2, 'name' => 'Bruno', 'extra' => 'ignorado'],
        ], 'x.csv')->send());

        $this->assertSame("id,name\r\n1,Ana\r\n2,Bruno\r\n", $out);
    }

    public function test_csv_with_list_of_columns_and_no_header(): void
    {
        $out = $this->capture(fn () => streamed_response::csv(
            [['id' => 1, 'name' => 'Ana', 'email' => 'ana@empresa.com.br']],
            'x.csv',
            ['email', 'id']
        )->send());

        $this->assertSame("email,id\r\nana@empresa.com.br,1\r\n", $out);

        $out = $this->capture(fn () => streamed_response::csv([['id' => 1]], 'x.csv', ['id'], ['header' => false])->send());

        $this->assertSame("1\r\n", $out);
    }

    public function test_csv_converts_values(): void
    {
        $customer       = new \stdClass();
        $customer->name = 'Mercado Sol';

        $row = new class ($customer) {
            public function __construct(private object $customer)
            {
            }

            public function to_array(): array
            {
                return [
                    'issued_at' => new \DateTimeImmutable('2026-03-05 14:30:00'),
                    'paid'      => true,
                    'canceled'  => false,
                    'status'    => invoice_status::paid,
                    'tags'      => ['atacado', 'são paulo'],
                    'discount'  => null,
                    'customer'  => $this->customer,
                    'total'     => 1500.5,
                ];
            }
        };

        $out = $this->capture(fn () => streamed_response::csv([$row], 'x.csv', [
            'issued_at', 'paid', 'canceled', 'status', 'tags', 'discount', 'customer.name', 'total', 'missing',
        ], ['header' => false])->send());

        $this->assertSame("\"2026-03-05 14:30:00\",1,0,paga,\"[\"\"atacado\"\",\"\"são paulo\"\"]\",,\"Mercado Sol\",1500.5,\r\n", $out);
    }

    public function test_csv_reads_plain_objects(): void
    {
        $row       = new \stdClass();
        $row->id   = 7;
        $row->name = 'Ana';

        $this->assertSame("id,name\r\n7,Ana\r\n", $this->capture(fn () => streamed_response::csv([$row], 'x.csv')->send()));
    }

    public function test_csv_neutralizes_formulas_but_keeps_negative_numbers(): void
    {
        $rows = [
            ['v' => '=HYPERLINK("http://mal.example","clique")'],
            ['v' => '+55 11 99999-0000'],
            ['v' => '-2+3'],
            ['v' => '@SUM(A1)'],
            ['v' => "\tcomando"],
            ['v' => '-150.75'],
            ['v' => -3],
            ['v' => 'texto normal'],
        ];

        $out = $this->capture(fn () => streamed_response::csv($rows, 'x.csv', ['v'], ['header' => false])->send());

        $this->assertSame(
            "\"'=HYPERLINK(\"\"http://mal.example\"\",\"\"clique\"\")\"\r\n"
            . "\"'+55 11 99999-0000\"\r\n"
            . "'-2+3\r\n"
            . "'@SUM(A1)\r\n"
            . "\"'\tcomando\"\r\n"
            . "-150.75\r\n"
            . "-3\r\n"
            . "\"texto normal\"\r\n",
            $out
        );

        $raw = $this->capture(fn () => streamed_response::csv([['v' => '=1+1']], 'x.csv', ['v'], ['header' => false, 'escape_formulas' => false])->send());

        $this->assertSame("=1+1\r\n", $raw);
    }

    public function test_csv_with_no_rows_still_has_the_header(): void
    {
        $this->assertSame("Número,Total\r\n", $this->capture(fn () => streamed_response::csv([], 'x.csv', ['number' => 'Número', 'total' => 'Total'])->send()));
        $this->assertSame('', $this->capture(fn () => streamed_response::csv([], 'x.csv')->send()));
    }

    public function test_csv_rejects_a_bad_delimiter(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        streamed_response::csv([], 'x.csv', null, ['delimiter' => ';;']);
    }

    public function test_csv_is_lazy_and_keeps_memory_constant_with_lazy_by_id(): void
    {
        $pdo = new fake_pdo('mysql');
        container::set('db', $pdo);
        $pdo->exec('CREATE TABLE invoices (id INTEGER PRIMARY KEY, number TEXT, customer TEXT, total TEXT)');
        $pdo->exec("WITH RECURSIVE n(x) AS (SELECT 1 UNION ALL SELECT x + 1 FROM n WHERE x < 200000) INSERT INTO invoices (id, number, customer, total) SELECT x, 'F-' || x, 'Cliente número ' || (x % 997), (x % 5000) || '.90' FROM n");

        $rows = (new builder($pdo, 'invoices'))->lazy_by_id(2000);

        // Nada roda antes do envio.
        $response = (new responder())->csv($rows, 'faturas.csv', ['number' => 'Número', 'customer' => 'Cliente', 'total' => 'Total']);

        $bytes   = 0;
        $lines   = 0;
        $hash    = hash_init('sha1');
        $before  = memory_get_usage();
        $highest = 0;

        // Cada pedaço impresso é contado e jogado fora, como se fosse para a rede.
        ob_start(function (string $chunk) use (&$bytes, &$lines, $hash, $before, &$highest): string {
            $bytes += strlen($chunk);
            $lines += substr_count($chunk, "\r\n");
            hash_update($hash, $chunk);
            $highest = max($highest, memory_get_usage() - $before);

            return '';
        }, 65536);

        $response->send();
        ob_end_clean();

        $this->assertSame(200001, $lines, 'cabeçalho + 200 mil linhas');
        $this->assertGreaterThan(7 * 1024 * 1024, $bytes);
        $this->assertLessThan(4 * 1024 * 1024, $highest, 'a memória cresceu com o tamanho do CSV');
    }

    // ─── URL assinada ───────────────────────────────────────────────────────

    public function test_signed_url_is_valid_until_it_expires(): void
    {
        $now = 1_800_000_000;
        $url = url_signer::sign('https://erp.empresa.com.br/pedidos/42/aprovar?origem=email', 60, $now);

        $this->assertStringStartsWith('https://erp.empresa.com.br/pedidos/42/aprovar?origem=email&expires=1800003600&signature=', $url);
        $this->assertMatchesRegularExpression('/signature=[0-9a-f]{64}$/', $url);

        $this->assertTrue(url_signer::valid($url, $now));
        $this->assertTrue(url_signer::valid($url, $now + 3599));
        $this->assertSame('expired', url_signer::check($url, $now + 3600));
        $this->assertSame('expired', url_signer::check($url, $now + 999999));
    }

    public function test_signed_url_without_expiry_never_expires(): void
    {
        $url = url_signer::sign('https://erp.empresa.com.br/newsletter/7/sair');

        $this->assertStringNotContainsString('expires=', $url);
        $this->assertTrue(url_signer::valid($url, PHP_INT_MAX));
    }

    public function test_signed_url_accepts_a_date(): void
    {
        $url = url_signer::sign('/nota/42', new \DateTimeImmutable('@1800000000'), 1);

        $this->assertStringContainsString('expires=1800000000', $url);
        $this->assertTrue(url_signer::valid($url, 1799999999));
        $this->assertFalse(url_signer::valid($url, 1800000000));
    }

    public static function tampered(): array
    {
        return [
            'outro pedido'           => [fn (string $u) => str_replace('/42/', '/43/', $u), 'invalid'],
            'prazo esticado'         => [fn (string $u) => preg_replace('/expires=\d+/', 'expires=9999999999', $u), 'invalid'],
            'parâmetro trocado'      => [fn (string $u) => str_replace('origem=email', 'origem=site', $u), 'invalid'],
            'parâmetro a mais'       => [fn (string $u) => $u . '&admin=1', 'invalid'],
            'parâmetro no meio'      => [fn (string $u) => str_replace('?origem', '?admin=1&origem', $u), 'invalid'],
            'assinatura trocada'     => [fn (string $u) => substr($u, 0, -1) . (str_ends_with($u, 'a') ? 'b' : 'a'), 'invalid'],
            'assinatura em maiúscula' => [fn (string $u) => preg_replace_callback('/signature=(\w+)/', fn ($m) => 'signature=' . strtoupper($m[1]), $u), 'invalid'],
            'assinatura vazia'       => [fn (string $u) => preg_replace('/signature=\w+/', 'signature=', $u), 'missing'],
            'sem assinatura'         => [fn (string $u) => preg_replace('/&signature=\w+/', '', $u), 'missing'],
            'duas assinaturas'       => [fn (string $u) => $u . '&signature=abc', 'invalid'],
            'sem prazo'              => [fn (string $u) => preg_replace('/&expires=\d+/', '', $u), 'invalid'],
            'caminho com barra a mais' => [fn (string $u) => str_replace('/aprovar', '/aprovar/', $u), 'invalid'],
        ];
    }

    #[DataProvider('tampered')]
    public function test_tampered_signed_url_is_refused(\Closure $tamper, string $reason): void
    {
        $url = url_signer::sign('https://erp.empresa.com.br/pedidos/42/aprovar?origem=email', 60);

        $this->assertTrue(url_signer::valid($url));
        $this->assertSame($reason, url_signer::check($tamper($url)));
    }

    public function test_signature_ignores_host_and_fragment(): void
    {
        $url = url_signer::sign('https://erp.empresa.com.br/nota/42?via=email', 10);

        $this->assertTrue(url_signer::valid(str_replace('https://erp.empresa.com.br', 'http://10.0.0.5:8080', $url)));
        $this->assertTrue(url_signer::valid(parse_url($url, PHP_URL_PATH) . '?' . parse_url($url, PHP_URL_QUERY)));
        $this->assertTrue(url_signer::valid($url . '#topo'));
    }

    public function test_resigning_replaces_the_old_signature(): void
    {
        $first  = url_signer::sign('https://erp.empresa.com.br/nota/42', 10, 1000);
        $second = url_signer::sign($first, 20, 1000);

        $this->assertSame(1, substr_count($second, 'signature='));
        $this->assertSame(1, substr_count($second, 'expires='));
        $this->assertStringContainsString('expires=2200', $second);
        $this->assertTrue(url_signer::valid($second, 1500));
    }

    public function test_another_app_key_refuses_the_link(): void
    {
        $url = url_signer::sign('/nota/42');

        config::set('system.app_key', 'outra-chave');

        $this->assertSame('invalid', url_signer::check($url));
    }

    public function test_signing_without_app_key_or_with_bad_expiry_throws(): void
    {
        try {
            url_signer::sign('/nota/42', 0);
            $this->fail('prazo zero deveria lançar');
        } catch (\InvalidArgumentException) {
        }

        config::set('system.app_key', '');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('system.app_key');
        url_signer::sign('/nota/42');
    }

    public function test_to_signed_on_a_named_route_with_encoded_parameters(): void
    {
        $router = new router('https://erp.empresa.com.br');
        $router->get('/pedidos/{order}/aprovar', fn () => '')->name('orders.approve');
        container::set('router', $router);

        $url = to('orders.approve', ['order' => 42, 'responsavel' => 'João Silva'])->signed(60);

        $this->assertStringStartsWith('https://erp.empresa.com.br/pedidos/42/aprovar?responsavel=Jo%C3%A3o+Silva&expires=', $url);
        $this->assertTrue(url_signer::valid($url));

        // A requisição que chega com essa URL passa no request() e no middleware.
        $_SERVER['REQUEST_URI'] = substr($url, strlen('https://erp.empresa.com.br'));

        $this->assertTrue((new request())->has_valid_signature());
        $this->assertTrue((new signed())->handle());
    }

    public function test_signed_middleware_refuses_with_403_json_on_the_api(): void
    {
        $url = url_signer::sign('/api/notas/42', 10);

        $_SERVER['REQUEST_URI'] = str_replace('/42', '/43', $url);
        $out                    = $this->capture(fn () => $this->assertFalse((new signed())->handle()));

        $this->assertSame('{"message":"Link inválido."}', $out);

        $_SERVER['REQUEST_URI'] = url_signer::sign('/api/notas/42', new \DateTimeImmutable('-1 minute'));
        $out                    = $this->capture(fn () => $this->assertFalse((new signed())->handle()));

        $this->assertSame('{"message":"Este link expirou."}', $out);
    }

    public function test_signed_is_a_built_in_middleware_alias(): void
    {
        $this->assertSame(signed::class, middleware_registry::resolve('signed'));
    }

    // ─── storage ────────────────────────────────────────────────────────────

    public function test_storage_read_stream_and_download_on_a_local_disk(): void
    {
        storage::put('contratos/2026/0042.pdf', '%PDF-1.4 contrato', 'private');

        $stream = storage::read_stream('contratos/2026/0042.pdf', 'private');

        $this->assertIsResource($stream);
        $this->assertSame('%PDF-1.4 contrato', stream_get_contents($stream));
        fclose($stream);

        $this->assertNull(storage::read_stream('contratos/nao-existe.pdf', 'private'));

        $download = storage::download('contratos/2026/0042.pdf', 'Contrato Mercado Sol.pdf', 'private');

        $this->assertInstanceOf(file_response::class, $download);
        $this->assertSame('attachment; filename="Contrato Mercado Sol.pdf"', $download->prepare([])['headers']['Content-Disposition']);
        $this->assertSame('%PDF-1.4 contrato', $this->capture(fn () => $download->send()));
        $this->assertSame('0042.pdf', storage::download('contratos/2026/0042.pdf', null, 'private')->name());
    }

    public function test_storage_download_refuses_missing_files_and_dot_dot(): void
    {
        try {
            storage::download('contratos/nao-existe.pdf', null, 'private');
            $this->fail('arquivo inexistente deveria lançar');
        } catch (\RuntimeException $e) {
            $this->assertSame('Arquivo não encontrado no storage: [contratos/nao-existe.pdf].', $e->getMessage());
        }

        $this->expectException(\InvalidArgumentException::class);
        storage::read_stream('../../config/system.php', 'private');
    }

    public function test_local_temporary_url_opens_for_ten_minutes_then_returns_403(): void
    {
        storage::put('notas/0042.pdf', '%PDF-1.4 nota 42', 'private');

        $now = time();
        $url = storage::temporary_url('notas/0042.pdf', 10, 'private');

        $this->assertStringStartsWith('https://erp.empresa.com.br/_files/private/notas/0042.pdf?expires=', $url);

        $server = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => substr($url, strlen('https://erp.empresa.com.br')), 'SCRIPT_NAME' => '/index.php'];

        [$code, $response] = temporary_files::resolve($server, $now + 599);

        $this->assertSame(200, $code);
        $this->assertSame('inline; filename="0042.pdf"', $response->prepare([])['headers']['Content-Disposition']);
        $this->assertSame('%PDF-1.4 nota 42', $this->capture(fn () => $response->send()));

        $this->assertSame([403, null], temporary_files::resolve($server, $now + 601));
    }

    public function test_local_temporary_url_with_download_name(): void
    {
        storage::put('notas/0042.pdf', '%PDF-1.4', 'private');

        $url    = storage::temporary_url('notas/0042.pdf', 5, 'private', ['download' => 'Nota fiscal 0042.pdf']);
        $server = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => substr($url, strlen('https://erp.empresa.com.br')), 'SCRIPT_NAME' => '/index.php'];

        [$code, $response] = temporary_files::resolve($server);

        $this->assertSame(200, $code);
        $this->assertSame('attachment; filename="Nota fiscal 0042.pdf"', $response->prepare([])['headers']['Content-Disposition']);

        // Trocar o nome do download invalida o link.
        $server['REQUEST_URI'] = str_replace('download=Nota', 'download=Outra', $server['REQUEST_URI']);

        $this->assertSame([403, null], temporary_files::resolve($server));
    }

    public function test_local_temporary_url_refuses_tampering_and_other_files(): void
    {
        storage::put('notas/0042.pdf', '%PDF-1.4', 'private');
        storage::put('notas/0043.pdf', '%PDF-1.4 outra empresa', 'private');

        $url    = storage::temporary_url('notas/0042.pdf', 5, 'private');
        $uri    = substr($url, strlen('https://erp.empresa.com.br'));
        $server = fn (string $uri, string $method = 'GET') => ['REQUEST_METHOD' => $method, 'REQUEST_URI' => $uri, 'SCRIPT_NAME' => '/index.php'];

        $this->assertSame([403, null], temporary_files::resolve($server(str_replace('0042', '0043', $uri))));
        $this->assertSame([403, null], temporary_files::resolve($server(str_replace('/private/', '/public/', $uri))));
        $this->assertSame([403, null], temporary_files::resolve($server('/_files/private/notas/0043.pdf')));
        $this->assertSame([405, null], temporary_files::resolve($server($uri, 'POST')));
        $this->assertSame(200, temporary_files::resolve($server($uri, 'HEAD'))[0]);

        // Assinatura certa para um caminho que tenta sair do disco: 404, sem ler nada.
        $evil = url_signer::sign('/_files/private/notas/..%2F..%2Fsegredo.txt', 5);
        $this->assertSame([404, null], temporary_files::resolve($server($evil)));

        // Arquivo apagado depois de gerar o link.
        storage::delete('notas/0042.pdf', 'private');
        $this->assertSame([404, null], temporary_files::resolve($server($uri)));
    }

    public function test_local_temporary_url_downloads_html_instead_of_rendering(): void
    {
        storage::put('anexos/pagina.html', '<script>alert(1)</script>', 'private');
        storage::put('anexos/logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>', 'private');

        foreach (['anexos/pagina.html', 'anexos/logo.svg'] as $path) {
            $url = storage::temporary_url($path, 5, 'private');

            [, $response] = temporary_files::resolve(['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => substr($url, 26), 'SCRIPT_NAME' => '/index.php']);

            $this->assertStringStartsWith('attachment;', $response->prepare([])['headers']['Content-Disposition'], $path);
        }
    }

    public function test_local_temporary_url_with_accents_spaces_and_a_site_in_a_subfolder(): void
    {
        config::set('system.url', 'https://empresa.com.br/erp');
        url_manager::reset_cache();

        storage::put('relatórios/março 2026/resumo 100%.pdf', '%PDF-1.4 resumo', 'private');

        $url = storage::temporary_url('relatórios/março 2026/resumo 100%.pdf', 5, 'private');

        $this->assertStringStartsWith('https://empresa.com.br/erp/_files/private/relat%C3%B3rios/mar%C3%A7o%202026/resumo%20100%25.pdf?expires=', $url);

        // O site em /erp: o front controller é /erp/index.php.
        $server = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => substr($url, strlen('https://empresa.com.br')), 'SCRIPT_NAME' => '/erp/index.php'];

        [$code, $response] = temporary_files::resolve($server);

        $this->assertSame(200, $code);
        $this->assertSame('%PDF-1.4 resumo', $this->capture(fn () => $response->send()));
        $this->assertSame("inline; filename=\"resumo 100_.pdf\"; filename*=UTF-8''resumo%20100%25.pdf", $response->prepare([])['headers']['Content-Disposition']);
    }

    public function test_temporary_url_needs_at_least_one_minute(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        storage::temporary_url('notas/0042.pdf', 0, 'private');
    }

    // ─── S3 pré-assinado ────────────────────────────────────────────────────

    public function test_presigned_query_matches_the_aws_reference_example(): void
    {
        // Exemplo da documentação da AWS (Authenticating Requests: Using Query Parameters).
        $query = aws_signature::presigned_query(
            'AKIAIOSFODNN7EXAMPLE',
            'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY',
            'us-east-1',
            's3',
            'GET',
            'examplebucket.s3.amazonaws.com',
            '/test.txt',
            [],
            86400,
            gmmktime(0, 0, 0, 5, 24, 2013)
        );

        $this->assertSame(
            'X-Amz-Algorithm=AWS4-HMAC-SHA256&X-Amz-Credential=AKIAIOSFODNN7EXAMPLE%2F20130524%2Fus-east-1%2Fs3%2Faws4_request'
            . '&X-Amz-Date=20130524T000000Z&X-Amz-Expires=86400&X-Amz-SignedHeaders=host'
            . '&X-Amz-Signature=aeeed9bbccd4d02ee5c0109b86d86835f995330da4c265957d157751f604d404',
            $query
        );
    }

    public function test_presigned_query_limits_and_ordering(): void
    {
        $this->assertSame('a=1&b=%20x&response-content-disposition=attachment%3B%20filename%3D%22a.pdf%22', aws_signature::canonical_query([
            'response-content-disposition' => 'attachment; filename="a.pdf"',
            'b'                            => ' x',
            'a'                            => '1',
        ]));

        foreach ([0, 604801] as $seconds) {
            try {
                aws_signature::presigned_query('k', 's', 'us-east-1', 's3', 'GET', 'h', '/a', [], $seconds, time());
                $this->fail("{$seconds} segundos deveria lançar");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_storage_temporary_url_on_s3_with_download_name(): void
    {
        config::set('storage.disks.files_s3', [
            'driver'   => 's3',
            'key'      => 'AKIAEXEMPLO',
            'secret'   => 'segredo',
            'region'   => 'sa-east-1',
            'bucket'   => 'empresa-notas',
        ]);

        $url = storage::temporary_url('notas/2026/nota 0042.pdf', 10, 'files_s3', ['download' => 'Nota fiscal 0042.pdf']);

        $this->assertStringStartsWith('https://empresa-notas.s3.sa-east-1.amazonaws.com/notas/2026/nota%200042.pdf?X-Amz-Algorithm=AWS4-HMAC-SHA256', $url);
        $this->assertStringContainsString('&X-Amz-Expires=600&', $url);
        $this->assertStringContainsString('response-content-disposition=attachment%3B%20filename%3D%22Nota%20fiscal%200042.pdf%22', $url);
        $this->assertMatchesRegularExpression('/&X-Amz-Signature=[0-9a-f]{64}$/', $url);

        $this->expectException(\InvalidArgumentException::class);
        storage::temporary_url('notas/a.pdf', 60 * 24 * 8, 'files_s3');
    }

    public function test_s3_temporary_url_with_path_style_endpoint(): void
    {
        $client = new s3_client([
            'key'      => 'minio',
            'secret'   => 'minio-secret',
            'bucket'   => 'contratos',
            'endpoint' => 'http://127.0.0.1:9000',
        ]);

        $url = $client->temporary_url('2026/0042.pdf', 300, [], gmmktime(12, 0, 0, 1, 15, 2026));

        $this->assertStringStartsWith('http://127.0.0.1:9000/contratos/2026/0042.pdf?X-Amz-Algorithm=AWS4-HMAC-SHA256&X-Amz-Credential=minio%2F20260115%2Fus-east-1%2Fs3%2Faws4_request&X-Amz-Date=20260115T120000Z&X-Amz-Expires=300', $url);

        // Mesmo instante, mesma URL; outro instante, outra assinatura.
        $this->assertSame($url, $client->temporary_url('2026/0042.pdf', 300, [], gmmktime(12, 0, 0, 1, 15, 2026)));
        $this->assertNotSame($url, $client->temporary_url('2026/0042.pdf', 300, [], gmmktime(12, 0, 1, 1, 15, 2026)));
    }
}
