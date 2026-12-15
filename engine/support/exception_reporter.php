<?php

namespace MUCRM\engine\support;

use MUCRM\engine\cache\cache_manager;
use MUCRM\engine\cache\store;
use MUCRM\engine\http\http;
use Throwable;
use WeakMap;

/**
 * Single place exceptions are reported: report(), the global error handler, the
 * HTTP kernel, and the queue worker all come through here.
 *
 *   report($e);                                   // helper
 *   exception_reporter::report($e, ['invoice_id' => 77]);
 *
 * What it does:
 *   - writes to the log (error level) the class, message, file, line, stack
 *     trace, previous exceptions (getPrevious), and the request method and path;
 *     the log adds request_id, trace_id, and user_id;
 *   - the same exception (class + file + line) is reported once per window
 *     (system.log.dedupe_seconds, default 60); the next one after the window carries
 *     'repeated' with how many were suppressed;
 *   - with system.log.report_to, it also sends over HTTP: a Sentry DSN
 *     (https://key@o1.ingest.sentry.io/123) or a webhook URL, which receives JSON;
 *   - ignores the classes in system.log.dont_report;
 *   - never throws: a failure while reporting becomes PHP's error_log().
 */
final class exception_reporter
{
    /** Exceptions already reported on this request (the kernel and the global handler do not repeat them). */
    private static ?WeakMap $reported = null;

    /** Repeat-window store swapped in tests. */
    private static ?store $store = null;

    /** Maximum stack-trace frames sent to Sentry. */
    private const MAX_FRAMES = 50;

    /** Maximum characters of the stack trace written to the log. */
    private const MAX_TRACE = 16000;

    /**
     * Reports the exception. Safe to call anywhere: it never throws.
     *
     * @param array<string, mixed> $context Extra data (sensitive keys become ***).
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
     * Whether this exception instance was already reported.
     */
    public static function reported(Throwable $exception): bool
    {
        return isset(self::reported_map()[$exception]);
    }

    /**
     * Tests: swaps the repeat-window store (null goes back to the 'exceptions' cache).
     */
    public static function use_store(?store $store): void
    {
        self::$store = $store;
    }

    /**
     * Tests: forgets the exceptions already reported and clears the repeat window of the swapped store.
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
     * system.log.dont_report: classes (or parent classes) that are not reported.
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
     * Repeat window: [is this the first in the window?, how many were suppressed before].
     * With no store available, it always reports.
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
            // A cache that is down must not hide the error.
            return [true, 0];
        }
    }

    /**
     * Identity of the exception for the repeat window: class, file, and line (the
     * message often carries ids that change on every occurrence).
     */
    public static function fingerprint(Throwable $exception): string
    {
        return sha1(get_class($exception) . '|' . $exception->getFile() . '|' . $exception->getLine());
    }

    /**
     * What goes to the log.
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
     * Method and path of the current HTTP request (without the query string, which may hold a token).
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

    // HTTP delivery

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
     * Sentry DSN (https://key@host/123 or https://key:secret@host/prefix/123)
     * → store endpoint URL and the X-Sentry-Auth header; null when it is not a DSN.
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
     * Event in Sentry's format (also accepted by GlitchTip and Bugsink).
     *
     * @param array<string, mixed> $details
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public static function sentry_event(Throwable $exception, array $details, array $context): array
    {
        // Sentry wants the cause first and the thrown exception last.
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
     * Stack-trace frames from oldest to newest (Sentry's order),
     * ending at the throw point.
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
     * JSON sent to any webhook.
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
