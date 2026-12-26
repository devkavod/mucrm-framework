<?php

namespace MUCRM\Tests\http;

use MUCRM\Tests\support\temp_project;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Erros num site de verdade (php -S): página para o navegador, JSON para a API, 404 para
 * um registro que não existe, e o erro fatal, que só aparece no fim do script.
 */
class error_response_server_test extends TestCase
{
    private static string $root = '';

    /** @var resource|null */
    private static $server = null;

    private static int $port = 0;

    public static function setUpBeforeClass(): void
    {
        if (!function_exists('proc_open') || !function_exists('curl_init')) {
            return;
        }

        self::$root = temp_project::create('mucrm_errors_', [
            'config/system.php' => <<<'PHP'
<?php

return [
    'theme'       => 'default',
    'url'         => 'http://127.0.0.1',
    'app_key'     => 'chave-do-teste-de-erros-0123456789abcdef',
    'environment' => 'local',
    'debug'       => false,
    'timezone'    => 'America/Sao_Paulo',
    'log'         => ['driver' => 'file', 'level' => 'debug', 'format' => 'line'],
    'cache'       => ['default' => 'file'],
];
PHP,
            'config/auth.php' => "<?php\n\nreturn ['allowed' => ['api' => ['*']]];\n",
            'app/http/middlewares/ensure_api_allowed.php' => <<<'PHP'
<?php

namespace MUCRM\http\middlewares;

class ensure_api_allowed extends \MUCRM\engine\http\middleware\middleware
{
    protected string $alias = 'api.allow';

    public function handle(): bool
    {
        return true;
    }
}
PHP,
            'routes/web.php' => <<<'PHP'
<?php

use MUCRM\engine\eloquent\model_not_found_exception;
use MUCRM\engine\support\facades\uri;

$pages = function () {
    uri::get('/erro', function () {
        echo 'metade da página';
        throw new RuntimeException('senha do banco: 123');
    });
    uri::get('/pedidos/{id}', fn () => throw new model_not_found_exception('Registro não encontrado na tabela pedidos'));
    uri::get('/bloqueado', fn () => abort(403));
    uri::get('/muitas', fn () => abort(429));
    uri::get('/memoria', function () {
        echo 'metade da página';
        ini_set('memory_limit', '32M');
        $rows = [];

        while (true) {
            $rows[] = str_repeat('x', 1000000);
        }
    });
};

$pages();
uri::group(['prefix' => 'api'], $pages);

uri::get('/ok', fn () => 'conteúdo');
uri::get('/pagina', function () {
    header('Content-Type: application/pdf');
    abort(404);
});
uri::put('/form', fn () => json(request()->all()))->without_csrf();

// Um relatório lento: outra aba da mesma pessoa não espera por ele.
uri::get('/entrar', function () {
    $_SESSION['pessoa'] = 'Ana';

    return 'ok';
});
uri::get('/relatorio', fn () => res()->stream(function () {
    echo $_SESSION['pessoa'], '|';
    flush();
    usleep(2500000);
    echo 'fim';
}));
PHP,
        ]);

        $socket     = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        // Como em produção: com display_errors ligado, o próprio PHP escreve o erro de memória na resposta.
        self::$server = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', '-S', '127.0.0.1:' . self::$port, '-t', self::$root . '/public', dirname(__DIR__, 2) . '/resources/server.php'],
            [1 => ['file', self::$root . '/storage/server.log', 'a'], 2 => ['file', self::$root . '/storage/server.log', 'a']],
            $pipes,
            self::$root . '/public',
            ['PHP_CLI_SERVER_WORKERS' => '4', 'APP_ENV' => 'local'] + getenv()
        ) ?: null;

        for ($i = 0; $i < 100 && !@fsockopen('127.0.0.1', self::$port, $code, $text, 0.1); $i++) {
            usleep(50000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$server)) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }

        self::$server = null;
        self::$root === '' || temp_project::remove(self::$root);
        self::$root = '';
    }

    protected function setUp(): void
    {
        if (!is_resource(self::$server)) {
            $this->markTestSkipped('Precisa de proc_open e curl.');
        }
    }

    #[DataProvider('pages')]
    public function test_browser_gets_the_page(string $path, int $status, string $text): void
    {
        $this->skip_when_php_dies_without_memory($path);

        [$sent, $type, $body] = $this->visit('GET', $path);

        $this->assertSame($status, $sent);
        $this->assertSame('text/html; charset=UTF-8', $type);
        $this->assertStringContainsString($text, $body);
        $this->assertStringNotContainsString('metade da página', $body);
        $this->assertStringNotContainsString('senha do banco', $body);
    }

    #[DataProvider('pages')]
    public function test_api_gets_json(string $path, int $status, string $text, string $message): void
    {
        $this->skip_when_php_dies_without_memory($path);

        foreach ([['/api' . $path, []], [$path, ['Accept: application/json']]] as [$url, $headers]) {
            [$sent, $type, $body] = $this->visit('GET', $url, $headers);

            $this->assertSame([$status, 'application/json; charset=utf-8', ['message' => $message]], [$sent, $type, json_decode($body, true)], $url . ': ' . $body);
        }
    }

    private function skip_when_php_dies_without_memory(string $path): void
    {
        if ($path === '/memoria' && !self::php_survives_without_memory()) {
            $this->markTestSkipped('Este PHP encerra o processo quando a memória acaba, mesmo sem o framework.');
        }
    }

    /**
     * Quando a memória acaba, o PHP ainda roda o register_shutdown_function(), e é ali que o
     * framework monta a página de erro. O pacote 8.1.34-14 do Ubuntu (ppa:ondrej/php) não roda.
     * A conferência é com PHP puro, sem o framework.
     */
    private static function php_survives_without_memory(): bool
    {
        static $survives = null;

        if ($survives === null) {
            $code = 'register_shutdown_function(function () { echo "fim"; });'
                . 'ini_set("memory_limit", "32M"); $rows = [];'
                . 'while (true) { $rows[] = str_repeat("x", 1000000); }';

            $process = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $text    = (string) stream_get_contents($pipes[1]);
            array_map('fclose', $pipes);
            proc_close($process);

            $survives = str_ends_with($text, 'fim');
        }

        return $survives;
    }

    /** @return array<string, array{string, int, string, string}> caminho, status, texto da página, mensagem do JSON */
    public static function pages(): array
    {
        return [
            'exceção'               => ['/erro', 500, 'Erro no servidor', 'Erro no servidor'],
            'registro não existe'   => ['/pedidos/9', 404, 'Página não encontrada', 'Página não encontrada'],
            'abort(403)'            => ['/bloqueado', 403, 'Acesso negado', 'Acesso negado'],
            'abort sem tradução'    => ['/muitas', 429, '429', 'Too Many Requests'],
            'rota não existe'       => ['/nada', 404, 'Página não encontrada', 'Página não encontrada'],
            'memória acabou'        => ['/memoria', 500, 'Erro no servidor', 'Erro no servidor'],
        ];
    }

    public function test_only_real_failures_go_to_the_log(): void
    {
        $this->visit('GET', '/pedidos/9');
        $this->visit('GET', '/erro');
        $this->visit('GET', '/memoria');

        $log = implode('', array_map('file_get_contents', glob(self::$root . '/storage/logs/*.log') ?: []));

        $this->assertStringContainsString('senha do banco', $log);
        $this->assertStringNotContainsString('tabela pedidos', $log);

        if (self::php_survives_without_memory()) {
            $this->assertStringContainsString('Allowed memory size', $log);
        }
    }

    public function test_error_after_another_content_type_is_html(): void
    {
        $this->assertSame([404, 'text/html; charset=UTF-8'], array_slice($this->visit('GET', '/pagina'), 0, 2));
    }

    public function test_head_sends_the_headers_without_the_body(): void
    {
        $this->assertSame([200, ''], [$this->visit('HEAD', '/ok')[0], $this->visit('HEAD', '/ok')[2]]);
    }

    public function test_form_sent_with_put(): void
    {
        $this->assertSame('{"name":"Ana"}', $this->visit('PUT', '/form', ['Content-Type: application/x-www-form-urlencoded'], 'name=Ana')[2]);
    }

    public function test_session_is_free_while_a_response_is_streamed(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            // O php -S do Windows atende uma requisição por vez: confere só que a sessão é lida.
            $this->visit('GET', '/entrar', [], null, $cookie);
            $this->assertSame('Ana|fim', $this->visit('GET', '/relatorio', ['Cookie: ' . $cookie])[2]);

            return;
        }

        $this->visit('GET', '/entrar', [], null, $cookie);

        $report = stream_socket_client('tcp://127.0.0.1:' . self::$port);
        fwrite($report, "GET /relatorio HTTP/1.0\r\nHost: 127.0.0.1\r\nCookie: {$cookie}\r\n\r\n");
        stream_set_timeout($report, 5);

        while (!str_contains((string) fgets($report), 'Ana')) {
            $this->assertFalse(feof($report));
        }

        $start = microtime(true);
        $this->assertSame('conteúdo', $this->visit('GET', '/ok', ['Cookie: ' . $cookie])[2]);
        $this->assertLessThan(1.5, microtime(true) - $start, 'a outra aba esperou o relatório acabar');
        fclose($report);
    }

    /**
     * @param list<string> $headers
     * @return array{int, string, string} status, Content-Type e corpo
     */
    private function visit(string $method, string $path, array $headers = [], ?string $body = null, ?string &$cookie = null): array
    {
        $curl = curl_init('http://127.0.0.1:' . self::$port . $path);
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_NOBODY         => $method === 'HEAD',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$cookie): int {
                if (preg_match('/^Set-Cookie: ([^;]+)/i', $line, $match) === 1) {
                    $cookie .= ($cookie === null ? '' : '; ') . trim($match[1]);
                }

                return strlen($line);
            },
        ] + ($body === null ? [] : [CURLOPT_POSTFIELDS => $body]));

        $response = (string) curl_exec($curl);
        $result   = [(int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE), (string) curl_getinfo($curl, CURLINFO_CONTENT_TYPE), $response];

        return $result;
    }
}
