<?php

namespace MUCRM\engine\support;

use MUCRM\engine\cache\cache_manager;
use MUCRM\engine\cache\store;
use MUCRM\engine\http\http;
use Throwable;
use WeakMap;

/**
 * Ponto único de relato de exceções: report(), o manipulador global de erros, o
 * kernel HTTP e o worker da fila passam por aqui.
 *
 *   report($e);                                   // helper
 *   exception_reporter::report($e, ['invoice_id' => 77]);
 *
 * O que faz:
 *   - grava no log (nível error) a classe, a mensagem, o arquivo, a linha, o stack
 *     trace, as exceções anteriores (getPrevious), o método e o caminho da requisição;
 *     o log acrescenta request_id, trace_id e user_id;
 *   - a mesma exceção (classe + arquivo + linha) é relatada uma vez por janela
 *     (system.log.dedupe_seconds, padrão 60); a próxima depois da janela leva
 *     'repeated' com quantas foram suprimidas;
 *   - com system.log.report_to, envia também por HTTP: uma DSN do Sentry
 *     (https://chave@o1.ingest.sentry.io/123) ou a URL de um webhook, que recebe JSON;
 *   - ignora as classes de system.log.dont_report;
 *   - nunca lança: um erro ao relatar vira error_log() do PHP.
 */
final class exception_reporter
{
    /** Exceções já relatadas nesta requisição (o kernel e o manipulador global não repetem). */
    private static ?WeakMap $reported = null;

    /** Store da janela de repetição trocado nos testes. */
    private static ?store $store = null;

    /** Máximo de quadros do stack trace enviados ao Sentry. */
    private const MAX_FRAMES = 50;

    /** Máximo de caracteres do stack trace gravado no log. */
    private const MAX_TRACE = 16000;

    /**
     * Relata a exceção. Seguro de chamar em qualquer lugar: nunca lança.
     *
     * @param array<string, mixed> $context Dados extras (as chaves sensíveis viram ***).
     */
    public static function report(Throwable $exception, array $context = []): void
    {
        try {
            self::handle($exception, $context);
        } catch (Throwable $failure) {
            error_log('MUCRM: falha ao relatar a exceção ' . get_class($exception) . ': ' . $failure->getMessage());
        }
    }

    /**
     * Se esta instância de exceção já foi relatada.
     */
    public static function reported(Throwable $exception): bool
    {
        return isset(self::reported_map()[$exception]);
    }

    /**
     * Testes: troca o store da janela de repetição (null volta ao cache 'exceptions').
     */
    public static function use_store(?store $store): void
    {
        self::$store = $store;
    }

    /**
     * Testes: esquece as exceções já relatadas e zera a janela de repetição do store trocado.
     */
    public static function flush_for_test(): void
    {
        self::$reported = null;

        if (self::$store !== null && method_exists(self::$store, 'flush')) {
            self::$store->flush();
        }
    }

    /**
     * @param array<string, mixed> $context
     */
    private static function handle(Throwable $exception, array $context): void
    {
        $map = self::reported_map();

        if (isset($map[$exception])) {
            return;
        }

        $map[$exception] = true;

        if (self::ignored($exception)) {
            return;
        }

        [$first, $repeated] = self::throttle($exception);

        if (!$first) {
            return;
        }

        $details = self::details($exception);

        if ($repeated > 0) {
            $details['repeated'] = $repeated;
        }

        log::error($exception->getMessage(), $details + $context);

        self::send_remote($exception, $details, $context);
    }

    /** @return WeakMap<Throwable, true> */
    private static function reported_map(): WeakMap
    {
        return self::$reported ??= new WeakMap();
    }

    private static function setting(string $key, mixed $default = null): mixed
    {
        return function_exists('config') ? config('system.log.' . $key, $default) : $default;
    }

    /**
     * system.log.dont_report: classes (ou classes-mãe) que não são relatadas.
     */
    private static function ignored(Throwable $exception): bool
    {
        foreach ((array) self::setting('dont_report', []) as $class) {
            if (is_string($class) && $exception instanceof $class) {
                return true;
            }
        }

        return false;
    }

    /**
     * Janela de repetição: [é a primeira da janela?, quantas foram suprimidas antes].
     * Sem store disponível, relata sempre.
     *
     * @return array{0: bool, 1: int}
     */
    private static function throttle(Throwable $exception): array
    {
        $window = (int) self::setting('dedupe_seconds', 60);

        if ($window <= 0) {
            return [true, 0];
        }

        try {
            $store = self::$store ?? cache_manager::store('exceptions');
            $key   = 'report_' . self::fingerprint($exception);

            if ($store->add_seconds($key, time(), $window)) {
                $repeated = (int) ($store->get($key . '_repeated') ?? 0);

                if ($repeated > 0) {
                    $store->forget($key . '_repeated');
                }

                return [true, $repeated];
            }

            $store->increment_seconds($key . '_repeated', 86400);

            return [false, 0];
        } catch (Throwable) {
            // Cache fora do ar não pode esconder o erro.
            return [true, 0];
        }
    }

    /**
     * Identidade da exceção para a janela de repetição: classe, arquivo e linha (a
     * mensagem costuma trazer ids que mudam a cada ocorrência).
     */
    public static function fingerprint(Throwable $exception): string
    {
        return sha1(get_class($exception) . '|' . $exception->getFile() . '|' . $exception->getLine());
    }

    /**
     * O que vai para o log.
     *
     * @return array<string, mixed>
     */
    public static function details(Throwable $exception): array
    {
        $details = [
            'exception' => get_class($exception),
            'file'      => $exception->getFile(),
            'line'      => $exception->getLine(),
        ];

        if ($exception->getCode() !== 0) {
            $details['code'] = $exception->getCode();
        }

        $request = self::request();

        if ($request !== []) {
            $details += $request;
        }

        $previous = [];

        for ($cause = $exception->getPrevious(); $cause !== null && count($previous) < 5; $cause = $cause->getPrevious()) {
            $previous[] = get_class($cause) . ': ' . $cause->getMessage() . ' (' . $cause->getFile() . ':' . $cause->getLine() . ')';
        }

        if ($previous !== []) {
            $details['previous'] = $previous;
        }

        $trace = $exception->getTraceAsString();

        if (strlen($trace) > self::MAX_TRACE) {
            $trace = substr($trace, 0, self::MAX_TRACE) . "\n... (cortado)";
        }

        $details['trace'] = $trace;

        return $details;
    }

    /**
     * Método e caminho da requisição HTTP atual (sem a query string, que pode ter token).
     *
     * @return array{method?: string, path?: string}
     */
    private static function request(): array
    {
        if (!isset($_SERVER['REQUEST_METHOD'])) {
            return [];
        }

        $path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');

        return [
            'method' => strtoupper((string) $_SERVER['REQUEST_METHOD']),
            'path'   => $path,
        ];
    }

    // ─── Envio por HTTP ──────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $details
     * @param array<string, mixed> $context
     */
    private static function send_remote(Throwable $exception, array $details, array $context): void
    {
        $target = trim((string) self::setting('report_to', ''));

        if ($target === '') {
            return;
        }

        $sentry = self::sentry_endpoint($target);
        $format = strtolower((string) self::setting('report_format', '')) ?: ($sentry !== null ? 'sentry' : 'webhook');

        try {
            if ($format === 'sentry' && $sentry !== null) {
                $response = http::timeout(3)
                    ->connect_timeout(2)
                    ->with_headers(['X-Sentry-Auth' => $sentry['auth']])
                    ->post($sentry['url'], self::sentry_event($exception, $details, $context));
            } else {
                $response = http::timeout(3)
                    ->connect_timeout(2)
                    ->post($target, self::webhook_payload($exception, $details, $context));
            }

            if ($response->status() >= 300) {
                log::warning('O destino de report_to recusou a exceção (HTTP ' . $response->status() . ').');
            }
        } catch (Throwable $failure) {
            log::warning('Falha ao enviar a exceção para report_to: ' . $failure->getMessage());
        }
    }

    /**
     * DSN do Sentry (https://chave@host/123 ou https://chave:segredo@host/prefixo/123)
     * → URL do endpoint store e o cabeçalho X-Sentry-Auth; null se não for uma DSN.
     *
     * @return array{url: string, auth: string}|null
     */
    public static function sentry_endpoint(string $dsn): ?array
    {
        $parts = parse_url($dsn);

        if (!is_array($parts) || empty($parts['user']) || empty($parts['host']) || empty($parts['path'])) {
            return null;
        }

        $path = rtrim($parts['path'], '/');
        $slash = strrpos($path, '/');
        $project = substr($path, $slash + 1);

        if (!ctype_digit($project)) {
            return null;
        }

        $prefix = substr($path, 0, $slash);
        $port   = isset($parts['port']) ? ':' . $parts['port'] : '';
        $scheme = $parts['scheme'] ?? 'https';

        $auth = 'Sentry sentry_version=7, sentry_client=mucrm/1.0, sentry_key=' . $parts['user'];

        if (!empty($parts['pass'])) {
            $auth .= ', sentry_secret=' . $parts['pass'];
        }

        return [
            'url'  => "{$scheme}://{$parts['host']}{$port}{$prefix}/api/{$project}/store/",
            'auth' => $auth,
        ];
    }

    /**
     * Evento no formato do Sentry (também aceito por GlitchTip e Bugsink).
     *
     * @param array<string, mixed> $details
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public static function sentry_event(Throwable $exception, array $details, array $context): array
    {
        // O Sentry quer a causa primeiro e a exceção lançada por último.
        $chain = [];

        for ($current = $exception; $current !== null && count($chain) < 6; $current = $current->getPrevious()) {
            array_unshift($chain, [
                'type'       => get_class($current),
                'value'      => $current->getMessage(),
                'stacktrace' => ['frames' => self::frames($current)],
            ]);
        }

        $ambient = log::ambient();

        $event = [
            'event_id'    => bin2hex(random_bytes(16)),
            'timestamp'   => gmdate('Y-m-d\TH:i:s\Z'),
            'level'       => 'error',
            'platform'    => 'php',
            'logger'      => 'mucrm',
            'server_name' => (string) gethostname(),
            'environment' => (string) self::config_value('system.environment', 'production'),
            'exception'   => ['values' => $chain],
            'tags'        => array_intersect_key($ambient, array_flip(['request_id', 'trace_id'])),
            'extra'       => log::redact(log::normalize($context)),
        ];

        if (isset($ambient['user_id'])) {
            $event['user'] = ['id' => (string) $ambient['user_id']];
        }

        if (isset($details['method'], $details['path'])) {
            $event['request'] = ['method' => $details['method'], 'url' => $details['path']];
        }

        if (isset($details['repeated'])) {
            $event['extra']['repeated'] = $details['repeated'];
        }

        return $event;
    }

    /**
     * Quadros do stack trace do mais antigo para o mais recente (ordem do Sentry),
     * terminando no ponto do throw.
     *
     * @return list<array{filename: string, lineno: int, function?: string}>
     */
    private static function frames(Throwable $exception): array
    {
        $frames = [];

        foreach (array_reverse($exception->getTrace()) as $frame) {
            $function = ($frame['class'] ?? '') . ($frame['type'] ?? '') . ($frame['function'] ?? '');

            $frames[] = array_filter([
                'filename' => (string) ($frame['file'] ?? '[interno]'),
                'lineno'   => (int) ($frame['line'] ?? 0),
                'function' => $function !== '' ? $function : null,
            ], static fn ($value) => $value !== null);
        }

        $frames[] = ['filename' => $exception->getFile(), 'lineno' => $exception->getLine()];

        return array_slice($frames, -self::MAX_FRAMES);
    }

    /**
     * JSON enviado para um webhook qualquer.
     *
     * @param array<string, mixed> $details
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public static function webhook_payload(Throwable $exception, array $details, array $context): array
    {
        $payload = [
            'event'       => 'exception',
            'app'         => (string) self::config_value('system.name', ''),
            'environment' => (string) self::config_value('system.environment', 'production'),
            'occurred_at' => date(DATE_ATOM),
            'exception'   => [
                'class'   => get_class($exception),
                'message' => $exception->getMessage(),
                'file'    => $exception->getFile(),
                'line'    => $exception->getLine(),
                'trace'   => $details['trace'] ?? '',
            ],
        ];

        foreach (['previous', 'method', 'path', 'repeated'] as $key) {
            if (isset($details[$key])) {
                $payload[$key] = $details[$key];
            }
        }

        $payload += log::ambient();

        if ($context !== []) {
            $payload['context'] = log::redact(log::normalize($context));
        }

        return $payload;
    }

    private static function config_value(string $key, mixed $default): mixed
    {
        return function_exists('config') ? (config($key) ?? $default) : $default;
    }
}
