<?php

namespace MUCRM\Tests\support;

use DomainException;
use InvalidArgumentException;
use LogicException;
use MUCRM\engine\cache\array_cache;
use MUCRM\engine\core\config;
use MUCRM\engine\support\exception_reporter;
use MUCRM\engine\support\log;
use MUCRM\engine\support\request_context;
use MUCRM\engine\testing\http_fake;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * exception_reporter: stack trace e contexto no log, uma vez por janela, envio para
 * webhook ou Sentry, dont_report, e o helper report().
 */
class exception_reporter_test extends TestCase
{
    private mixed $previousConfig;

    /** @var resource */
    private $stderr;

    private array_cache $store;

    private array $server;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousConfig = config('system.log');
        $this->server         = $_SERVER;
        $this->stderr         = fopen('php://memory', 'w+b');
        $this->store          = new array_cache('exceptions_test');

        // Tudo vai para um stderr em memória, em JSON, para o teste ler.
        config::set('system.log', ['driver' => 'stderr', 'format' => 'json']);
        log::use_stderr_for_test($this->stderr);
        exception_reporter::use_store($this->store);
        exception_reporter::flush_for_test();
        request_context::end();
    }

    protected function tearDown(): void
    {
        config::set('system.log', $this->previousConfig);
        log::use_stderr_for_test(null);
        exception_reporter::use_store(new array_cache('exceptions'));
        exception_reporter::flush_for_test();
        http_fake::clear();
        request_context::end();
        $_SERVER = $this->server;

        parent::tearDown();
    }

    private function settings(array $extra): void
    {
        config::set('system.log', ['driver' => 'stderr', 'format' => 'json'] + $extra);
    }

    /** @return list<array<string, mixed>> */
    private function records(): array
    {
        rewind($this->stderr);

        $lines = array_filter(explode(PHP_EOL, (string) stream_get_contents($this->stderr)));

        return array_values(array_map(static fn (string $line): array => json_decode($line, true), $lines));
    }

    /** Exceção sempre na mesma linha: mesma impressão digital. */
    private function same_place(string $message): RuntimeException
    {
        return new RuntimeException($message);
    }

    // ─── Log ─────────────────────────────────────────────────────────────────

    public function test_logs_class_file_line_and_stack_trace(): void
    {
        request_context::start('req-500');

        $exception = new RuntimeException('Cliente 77 sem e-mail', 12);
        exception_reporter::report($exception, ['invoice_id' => 981]);

        $record = $this->records()[0];

        $this->assertSame('error', $record['level']);
        $this->assertSame('Cliente 77 sem e-mail', $record['message']);
        $this->assertSame('req-500', $record['request_id']);
        $this->assertSame(RuntimeException::class, $record['context']['exception']);
        $this->assertSame(__FILE__, $record['context']['file']);
        $this->assertSame($exception->getLine(), $record['context']['line']);
        $this->assertSame(12, $record['context']['code']);
        $this->assertStringContainsString('#0 ', $record['context']['trace']);
        $this->assertSame(981, $record['context']['invoice_id']);
    }

    public function test_previous_exceptions_go_along(): void
    {
        $cause   = new LogicException('Conexão recusada');
        $wrapper = new RuntimeException('Não foi possível emitir a nota', 0, $cause);

        exception_reporter::report($wrapper);

        $previous = $this->records()[0]['context']['previous'];

        $this->assertCount(1, $previous);
        $this->assertStringStartsWith('LogicException: Conexão recusada (', $previous[0]);
    }

    public function test_http_request_method_and_path_without_query(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'post';
        $_SERVER['REQUEST_URI']    = '/faturas/77/pagar?token=segredo';

        exception_reporter::report(new RuntimeException('falhou'));

        $context = $this->records()[0]['context'];

        $this->assertSame('POST', $context['method']);
        $this->assertSame('/faturas/77/pagar', $context['path']);
        $this->assertStringNotContainsString('segredo', json_encode($this->records()));
    }

    public function test_context_is_redacted(): void
    {
        exception_reporter::report(new RuntimeException('login'), ['email' => 'ana@empresa.com', 'password' => 'segredo123']);

        $context = $this->records()[0]['context'];

        $this->assertSame('***', $context['password']);
        $this->assertSame('ana@empresa.com', $context['email']);
    }

    public function test_long_trace_is_cut(): void
    {
        $deep = function (int $n) use (&$deep): RuntimeException {
            return $n === 0 ? new RuntimeException('fundo') : $deep($n - 1);
        };

        // 400 quadros de closure passam de 16 mil caracteres no getTraceAsString().
        $exception = $deep(400);
        exception_reporter::report($exception);

        $trace = $this->records()[0]['context']['trace'];

        $this->assertLessThanOrEqual(16100, strlen($trace));
        $this->assertStringEndsWith('(cortado)', $trace);
    }

    // ─── Uma vez por janela ──────────────────────────────────────────────────

    public function test_same_instance_is_reported_once(): void
    {
        $exception = new RuntimeException('uma vez');

        exception_reporter::report($exception);
        exception_reporter::report($exception);

        $this->assertCount(1, $this->records());
        $this->assertTrue(exception_reporter::reported($exception));
        $this->assertFalse(exception_reporter::reported(new RuntimeException('outra')));
    }

    public function test_repeated_exception_is_reported_once_per_window(): void
    {
        $exceptions = [];

        for ($i = 1; $i <= 1000; $i++) {
            $exceptions[] = $this->same_place("Pedido {$i} sem estoque");
        }

        foreach ($exceptions as $exception) {
            exception_reporter::report($exception);
        }

        $this->assertCount(1, $this->records());
        $this->assertSame('Pedido 1 sem estoque', $this->records()[0]['message']);

        // A janela passou: a próxima leva quantas foram suprimidas.
        $this->store->forget('report_' . exception_reporter::fingerprint($exceptions[0]));

        exception_reporter::report($this->same_place('Pedido 1001 sem estoque'));

        $records = $this->records();
        $this->assertCount(2, $records);
        $this->assertSame(999, $records[1]['context']['repeated']);
    }

    public function test_different_places_are_reported_separately(): void
    {
        exception_reporter::report(new RuntimeException('a'));
        exception_reporter::report(new RuntimeException('b'));
        exception_reporter::report(new DomainException('c'));

        $this->assertCount(3, $this->records());
    }

    public function test_window_zero_reports_everything(): void
    {
        $this->settings(['dedupe_seconds' => 0]);

        foreach ([1, 2, 3] as $i) {
            exception_reporter::report($this->same_place("erro {$i}"));
        }

        $this->assertCount(3, $this->records());
    }

    public function test_dont_report(): void
    {
        $this->settings(['dont_report' => [InvalidArgumentException::class]]);

        exception_reporter::report(new InvalidArgumentException('validação'));
        exception_reporter::report(new \UnexpectedValueException('outra família'));

        $this->assertCount(1, $this->records());
    }

    public function test_reporter_never_throws(): void
    {
        // Contexto que o json_encode não consegue serializar não pode derrubar quem relata.
        $resource = fopen('php://memory', 'r');

        exception_reporter::report(new RuntimeException('com recurso'), ['handle' => $resource, 'nan' => NAN]);

        $this->assertCount(1, $this->records());
        $this->assertSame('[resource]', $this->records()[0]['context']['handle']);
    }

    // ─── report() ────────────────────────────────────────────────────────────

    public function test_report_helper_uses_the_reporter(): void
    {
        report(new RuntimeException('pelo helper'), ['order_id' => 5]);
        report('só uma mensagem', ['order_id' => 6]);

        $records = $this->records();

        $this->assertSame('pelo helper', $records[0]['message']);
        $this->assertArrayHasKey('trace', $records[0]['context']);
        $this->assertSame(5, $records[0]['context']['order_id']);
        $this->assertSame('só uma mensagem', $records[1]['message']);
        $this->assertArrayNotHasKey('trace', $records[1]['context']);
    }

    // ─── Onde o relato acontece ──────────────────────────────────────────────

    public function test_http_kernel_reports_before_closing_the_request_context(): void
    {
        // Sem isso, o finally fecha o request_context e o manipulador global relata sem request_id.
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/engine/core/kernel.php');

        $this->assertMatchesRegularExpression(
            '/catch \(\\\\Throwable \$e\) \{.*?exception_reporter::report\(\$e\);.*?self::finish_request\(500\);\s*throw \$e;\s*\} finally \{\s*self::finish_request\(\);\s*\\\\MUCRM\\\\engine\\\\support\\\\request_context::end\(\);/s',
            $source
        );
    }

    public function test_global_handlers_use_the_reporter(): void
    {
        $runtime = (string) file_get_contents(dirname(__DIR__, 2) . '/engine/foundation/autoload_runtime.php');

        // Exceção não capturada e erro fatal (shutdown).
        $this->assertSame(2, substr_count($runtime, 'exception_reporter::report('));
        $this->assertStringNotContainsString("log::error('Fatal Exception'", $runtime);
    }

    // ─── report_to ───────────────────────────────────────────────────────────

    public function test_webhook_receives_json(): void
    {
        http_fake::fake(['*' => ['status' => 204]]);
        $this->settings(['report_to' => 'https://alertas.empresa.com/erros']);
        request_context::start('req-hook');
        request_context::set('user_id', 7);

        $cause = new LogicException('timeout no ERP');
        exception_reporter::report(new RuntimeException('Pedido não sincronizado', 0, $cause), ['order_id' => 9, 'token' => 'x']);

        $sent = http_fake::recorded();

        $this->assertCount(1, $sent);
        $this->assertSame('POST', $sent[0]['method']);
        $this->assertSame('https://alertas.empresa.com/erros', $sent[0]['url']);

        $payload = $sent[0]['data'];

        $this->assertSame('exception', $payload['event']);
        $this->assertSame(RuntimeException::class, $payload['exception']['class']);
        $this->assertSame('Pedido não sincronizado', $payload['exception']['message']);
        $this->assertStringContainsString('#0 ', $payload['exception']['trace']);
        $this->assertStringStartsWith('LogicException: timeout no ERP', $payload['previous'][0]);
        $this->assertSame('req-hook', $payload['request_id']);
        $this->assertSame(7, $payload['user_id']);
        $this->assertSame(['order_id' => 9, 'token' => '***'], $payload['context']);
    }

    public function test_webhook_follows_the_window(): void
    {
        http_fake::fake(['*' => ['status' => 200]]);
        $this->settings(['report_to' => 'https://alertas.empresa.com/erros']);

        foreach ([1, 2, 3] as $i) {
            exception_reporter::report($this->same_place("erro {$i}"));
        }

        $this->assertCount(1, http_fake::recorded());
        $this->assertCount(1, $this->records());
    }

    public function test_sentry_dsn(): void
    {
        http_fake::fake(['*' => ['status' => 200, 'body' => '{"id":"x"}']]);
        $this->settings(['report_to' => 'https://chave123@o99.ingest.sentry.io/456']);
        request_context::start('req-sentry');

        $cause = new LogicException('causa');
        exception_reporter::report(new RuntimeException('lançada', 0, $cause), ['password' => 'p']);

        $sent = http_fake::recorded();

        $this->assertCount(1, $sent);
        $this->assertSame('https://o99.ingest.sentry.io/api/456/store/', $sent[0]['url']);
        $this->assertStringContainsString('sentry_key=chave123', $sent[0]['headers']['X-Sentry-Auth']);
        $this->assertStringContainsString('sentry_version=7', $sent[0]['headers']['X-Sentry-Auth']);

        $event = $sent[0]['data'];

        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $event['event_id']);
        $this->assertSame('php', $event['platform']);
        $this->assertSame('req-sentry', $event['tags']['request_id']);
        $this->assertSame(['password' => '***'], $event['extra']);

        // A causa primeiro, a lançada por último (ordem do Sentry).
        $values = $event['exception']['values'];
        $this->assertSame([LogicException::class, RuntimeException::class], array_column($values, 'type'));
        $this->assertSame('lançada', $values[1]['value']);

        // O último quadro é o ponto do throw.
        $frames = $values[1]['stacktrace']['frames'];
        $this->assertSame(__FILE__, end($frames)['filename']);
    }

    public function test_report_format_can_force_webhook(): void
    {
        http_fake::fake(['*' => ['status' => 200]]);
        $this->settings([
            'report_to'     => 'https://chave@o1.ingest.sentry.io/1',
            'report_format' => 'webhook',
        ]);

        exception_reporter::report(new RuntimeException('x'));

        $this->assertSame('https://chave@o1.ingest.sentry.io/1', http_fake::recorded()[0]['url']);
        $this->assertSame('exception', http_fake::recorded()[0]['data']['event']);
    }

    public function test_remote_failure_is_logged_and_never_thrown(): void
    {
        http_fake::fake(['*' => ['status' => 500]]);
        $this->settings(['report_to' => 'https://alertas.empresa.com/erros']);

        exception_reporter::report(new RuntimeException('primeira'));

        $records = $this->records();

        $this->assertCount(2, $records);
        $this->assertSame('error', $records[0]['level']);
        $this->assertSame('warning', $records[1]['level']);
        $this->assertStringContainsString('recusou a exceção (HTTP 500)', $records[1]['message']);
    }

    public function test_sentry_endpoint_parsing(): void
    {
        $this->assertSame(
            ['url' => 'https://sentry.empresa.com:9000/sentry/api/12/store/', 'auth' => 'Sentry sentry_version=7, sentry_client=mucrm/1.0, sentry_key=pub, sentry_secret=priv'],
            exception_reporter::sentry_endpoint('https://pub:priv@sentry.empresa.com:9000/sentry/12')
        );

        $this->assertNull(exception_reporter::sentry_endpoint('https://alertas.empresa.com/erros'));
        $this->assertNull(exception_reporter::sentry_endpoint('https://chave@sentry.io/projeto'));
        $this->assertNull(exception_reporter::sentry_endpoint('não é url'));
    }
}
