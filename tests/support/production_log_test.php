<?php

namespace MUCRM\Tests\support;

use DateTimeImmutable;
use MUCRM\engine\core\config;
use MUCRM\engine\support\log;
use MUCRM\engine\support\log_writer;
use MUCRM\engine\support\request_context;
use MUCRM\engine\telemetry\array_exporter;
use MUCRM\engine\telemetry\tracer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Log de produção: níveis do PSR-3 com mínimo, drivers file/daily/stderr, formatos
 * line/json, request_id/trace_id/user_id em toda linha e redação de chaves sensíveis.
 */
class production_log_test extends TestCase
{
    private mixed $previousConfig;

    /** Canal único por teste: os arquivos de um teste não se misturam com os de outro. */
    private string $channel;

    /** @var resource */
    private $stderr;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousConfig = config('system.log');
        $this->channel        = 'plog_' . bin2hex(random_bytes(4));
        $this->stderr         = fopen('php://memory', 'w+b');

        log::use_stderr_for_test($this->stderr);
        log_writer::forget_pruning();
        request_context::end();
    }

    protected function tearDown(): void
    {
        config::set('system.log', $this->previousConfig);
        log::use_stderr_for_test(null);
        request_context::end();
        tracer::flush_for_test();

        foreach (glob($this->dir() . '/' . $this->channel . '*.log') ?: [] as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    private function configure(array $log): void
    {
        config::set('system.log', $log);
    }

    private function dir(): string
    {
        return storage_path('logs');
    }

    private function writer(): log_writer
    {
        return log::channel($this->channel);
    }

    /** @return list<string> */
    private function file_lines(?string $file = null): array
    {
        $path = $file ?? $this->dir() . '/' . $this->channel . '.log';

        return is_file($path) ? array_values(array_filter(explode(PHP_EOL, (string) file_get_contents($path)))) : [];
    }

    /** @return list<string> */
    private function stderr_lines(): array
    {
        rewind($this->stderr);

        return array_values(array_filter(explode(PHP_EOL, (string) stream_get_contents($this->stderr))));
    }

    // ─── Configuração ────────────────────────────────────────────────────────

    public function test_defaults_keep_the_old_behavior(): void
    {
        $this->configure([]);

        $this->assertSame([
            'driver' => 'file',
            'level'  => 'debug',
            'format' => 'line',
            'days'   => 14,
            'redact' => log::DEFAULT_REDACT,
        ], log::settings());
    }

    public function test_invalid_values_fall_back_to_defaults(): void
    {
        $this->configure(['driver' => 'syslog', 'level' => 'barulho', 'format' => 'xml', 'days' => -3]);

        $settings = log::settings();

        $this->assertSame('file', $settings['driver']);
        $this->assertSame('debug', $settings['level']);
        $this->assertSame('line', $settings['format']);
        $this->assertSame(0, $settings['days']);
    }

    // ─── Níveis ──────────────────────────────────────────────────────────────

    public function test_all_psr3_levels(): void
    {
        $this->configure(['driver' => 'stderr']);

        foreach (array_keys(log::LEVELS) as $level) {
            $this->writer()->{$level}("mensagem {$level}");
        }

        $lines = $this->stderr_lines();

        $this->assertCount(8, $lines);

        foreach (array_keys(log::LEVELS) as $i => $level) {
            $this->assertStringContainsString($this->channel . '.' . strtoupper($level) . ": mensagem {$level}", $lines[$i]);
        }
    }

    public function test_static_methods_cover_every_level(): void
    {
        foreach (array_keys(log::LEVELS) as $level) {
            $this->assertTrue(method_exists(log::class, $level), "log::{$level}()");
            $this->assertTrue(method_exists(log_writer::class, $level), "log_writer::{$level}()");
        }
    }

    /** @return array<string, array{string, list<string>}> */
    public static function minimum_levels(): array
    {
        return [
            'debug grava tudo'      => ['debug', array_keys(log::LEVELS)],
            'warning corta o resto' => ['warning', ['warning', 'error', 'critical', 'alert', 'emergency']],
            'error em produção'     => ['error', ['error', 'critical', 'alert', 'emergency']],
            'só emergency'          => ['emergency', ['emergency']],
        ];
    }

    #[DataProvider('minimum_levels')]
    public function test_minimum_level(string $minimum, array $written): void
    {
        $this->configure(['driver' => 'stderr', 'format' => 'json', 'level' => $minimum]);

        foreach (array_keys(log::LEVELS) as $level) {
            $this->writer()->write($level, $level);
        }

        $levels = array_map(static fn (string $line): string => json_decode($line, true)['level'], $this->stderr_lines());

        $this->assertSame($written, $levels);
    }

    public function test_unknown_level_counts_as_info(): void
    {
        $this->configure(['driver' => 'stderr', 'level' => 'notice']);

        $this->writer()->write('success', 'abaixo de notice');
        $this->assertSame([], $this->stderr_lines());

        $this->configure(['driver' => 'stderr', 'level' => 'info']);

        $this->writer()->write('success', 'agora passa');
        $this->assertStringContainsString('.SUCCESS: agora passa', $this->stderr_lines()[0]);
    }

    // ─── Formatos ────────────────────────────────────────────────────────────

    public function test_line_format_in_file_is_unchanged(): void
    {
        $this->configure([]);

        $this->writer()->error('Gateway recusou', ['invoice_id' => 77]);

        $this->assertMatchesRegularExpression(
            '/^\[\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\] ERROR: Gateway recusou \{"invoice_id":77\}$/',
            $this->file_lines()[0]
        );
    }

    public function test_json_format_one_object_per_line(): void
    {
        $this->configure(['format' => 'json']);
        request_context::start('req-abc');

        $this->writer()->warning('Estoque baixo', ['sku' => 'CAD-01', 'quantity' => 2]);
        $this->writer()->info("Linha com\nquebra");

        $lines = $this->file_lines();
        $this->assertCount(2, $lines);

        $first = json_decode($lines[0], true);

        $this->assertSame('warning', $first['level']);
        $this->assertSame($this->channel, $first['channel']);
        $this->assertSame('Estoque baixo', $first['message']);
        $this->assertSame('req-abc', $first['request_id']);
        $this->assertSame(['sku' => 'CAD-01', 'quantity' => 2], $first['context']);
        $this->assertNotFalse(DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s.vP', $first['timestamp']));

        // A quebra de linha da mensagem fica escapada: continua um objeto por linha.
        $this->assertSame("Linha com\nquebra", json_decode($lines[1], true)['message']);
        $this->assertArrayNotHasKey('context', json_decode($lines[1], true));
    }

    public function test_json_survives_invalid_utf8_and_objects(): void
    {
        $this->configure(['driver' => 'stderr', 'format' => 'json']);

        $this->writer()->error('Importação', [
            'raw'       => "nome \xC3\x28 quebrado",
            'when'      => new DateTimeImmutable('2026-12-13 10:00:00+00:00'),
            'exception' => new RuntimeException('falhou', 3),
            'model'     => new \stdClass(),
        ]);

        $record = json_decode($this->stderr_lines()[0], true);

        $this->assertIsArray($record);
        $this->assertSame('2026-12-13T10:00:00+00:00', $record['context']['when']);
        $this->assertSame(RuntimeException::class, $record['context']['exception']['class']);
        $this->assertSame('falhou', $record['context']['exception']['message']);
        $this->assertSame('[stdClass]', $record['context']['model']);
    }

    // ─── Contexto do ciclo ───────────────────────────────────────────────────

    public function test_every_line_carries_request_trace_and_user(): void
    {
        $this->configure(['driver' => 'stderr', 'format' => 'json']);

        tracer::set_exporter(new array_exporter());
        request_context::start('req-777');
        request_context::set('user_id', 42);
        $span = tracer::start('http.request');

        $this->writer()->info('Pedido criado');

        tracer::end($span);

        $record = json_decode($this->stderr_lines()[0], true);

        $this->assertSame('req-777', $record['request_id']);
        $this->assertSame($span->traceId, $record['trace_id']);
        $this->assertSame(42, $record['user_id']);
    }

    public function test_context_given_by_hand_wins(): void
    {
        $this->configure(['driver' => 'stderr', 'format' => 'json']);
        request_context::start('do-ciclo');

        $this->writer()->info('job', ['request_id' => 'do-job']);

        $this->assertSame('do-job', json_decode($this->stderr_lines()[0], true)['request_id']);
    }

    public function test_without_cycle_there_are_no_ids(): void
    {
        $this->configure(['driver' => 'stderr', 'format' => 'json']);

        $this->writer()->info('cron');

        $record = json_decode($this->stderr_lines()[0], true);

        $this->assertArrayNotHasKey('request_id', $record);
        $this->assertArrayNotHasKey('trace_id', $record);
        $this->assertArrayNotHasKey('user_id', $record);
    }

    // ─── Redação ─────────────────────────────────────────────────────────────

    public function test_sensitive_keys_are_redacted_at_any_depth(): void
    {
        $this->configure(['driver' => 'stderr', 'format' => 'json']);

        $this->writer()->info('Cadastro', [
            'email'                 => 'ana@empresa.com',
            'password'              => 'segredo123',
            'password_confirmation' => 'segredo123',
            'customer'              => ['name' => 'Ana', 'CPF' => '123.456.789-00', 'card_number' => '4111111111111111'],
            'headers'               => ['Authorization' => 'Bearer abc', 'Accept' => 'application/json'],
            'api_key'               => 'k-1',
            'items'                 => [['sku' => 'A', 'access_token' => 't']],
        ]);

        $context = json_decode($this->stderr_lines()[0], true)['context'];

        $this->assertSame('ana@empresa.com', $context['email']);
        $this->assertSame('***', $context['password']);
        $this->assertSame('***', $context['password_confirmation']);
        $this->assertSame('Ana', $context['customer']['name']);
        $this->assertSame('***', $context['customer']['CPF']);
        $this->assertSame('***', $context['customer']['card_number']);
        $this->assertSame('***', $context['headers']['Authorization']);
        $this->assertSame('application/json', $context['headers']['Accept']);
        $this->assertSame('***', $context['api_key']);
        $this->assertSame('***', $context['items'][0]['access_token']);
        $this->assertStringNotContainsString('segredo123', $this->stderr_lines()[0]);
    }

    public function test_redacted_in_line_format_too(): void
    {
        $this->configure([]);

        $this->writer()->warning('Login falhou', ['email' => 'ana@empresa.com', 'password' => 'segredo123']);

        $this->assertStringContainsString('"password":"***"', $this->file_lines()[0]);
        $this->assertStringNotContainsString('segredo123', $this->file_lines()[0]);
    }

    public function test_redact_list_comes_from_config(): void
    {
        $this->configure(['driver' => 'stderr', 'format' => 'json', 'redact' => ['salary', 'pis']]);

        $this->writer()->info('Folha', ['salary' => '9000.00', 'pis_number' => '1', 'password' => 'agora-aparece']);

        $context = json_decode($this->stderr_lines()[0], true)['context'];

        $this->assertSame('***', $context['salary']);
        $this->assertSame('***', $context['pis_number']);
        $this->assertSame('agora-aparece', $context['password']);
    }

    // ─── Drivers ─────────────────────────────────────────────────────────────

    public function test_container_stderr_json_with_request_id_and_redacted_password(): void
    {
        // O critério do item: contêiner com stderr + json, uma linha por evento.
        $this->configure(['driver' => 'stderr', 'format' => 'json', 'level' => 'info']);
        request_context::start('req-container');

        $this->writer()->debug('não aparece em info');
        $this->writer()->info('Login', ['email' => 'ana@empresa.com', 'password' => 'segredo123']);
        $this->writer()->error('Falha no pagamento', ['invoice_id' => 981]);

        $lines = $this->stderr_lines();

        $this->assertCount(2, $lines);
        $this->assertSame('req-container', json_decode($lines[0], true)['request_id']);
        $this->assertSame('***', json_decode($lines[0], true)['context']['password']);
        $this->assertSame('req-container', json_decode($lines[1], true)['request_id']);
        $this->assertFileDoesNotExist($this->dir() . '/' . $this->channel . '.log');
    }

    public function test_daily_writes_one_file_per_day(): void
    {
        $this->configure(['driver' => 'daily']);

        $this->writer()->info('hoje');

        $file = $this->dir() . '/' . $this->channel . '-' . date('Y-m-d') . '.log';

        $this->assertStringContainsString('INFO: hoje', $this->file_lines($file)[0]);
        $this->assertFileDoesNotExist($this->dir() . '/' . $this->channel . '.log');
    }

    public function test_daily_deletes_files_past_retention(): void
    {
        $day = fn (int $ago): string => $this->dir() . '/' . $this->channel . '-' . date('Y-m-d', strtotime("-{$ago} days")) . '.log';

        foreach ([13, 14, 30] as $ago) {
            file_put_contents($day($ago), "antigo\n");
        }

        // Arquivos que não são do canal ficam.
        $other = $this->dir() . '/' . $this->channel . 'x-2001-01-01.log';
        file_put_contents($other, "outro canal\n");

        $this->configure(['driver' => 'daily', 'days' => 14]);
        $this->writer()->info('hoje');

        $this->assertFileExists($day(0));
        $this->assertFileExists($day(13), 'Com 14 dias, ficam hoje e os 13 anteriores.');
        $this->assertFileDoesNotExist($day(14));
        $this->assertFileDoesNotExist($day(30));
        $this->assertFileExists($other);

        @unlink($other);
    }

    public function test_daily_with_zero_days_keeps_everything(): void
    {
        $old = $this->dir() . '/' . $this->channel . '-2020-01-01.log';
        file_put_contents($old, "antigo\n");

        $this->configure(['driver' => 'daily', 'days' => 0]);
        $this->writer()->info('hoje');

        $this->assertFileExists($old);
    }

    public function test_daily_prunes_once_per_day_per_process(): void
    {
        $this->configure(['driver' => 'daily', 'days' => 1]);
        $this->writer()->info('primeira');

        // Um arquivo antigo que aparece depois da primeira limpeza do dia fica até amanhã.
        $old = $this->dir() . '/' . $this->channel . '-2020-01-01.log';
        file_put_contents($old, "antigo\n");

        $this->writer()->info('segunda');
        $this->assertFileExists($old);

        log_writer::forget_pruning();
        $this->writer()->info('terceira');
        $this->assertFileDoesNotExist($old);
    }
}
