<?php

namespace MUCRM\engine\support;

use MUCRM\engine\cache\cache_manager;
use MUCRM\engine\cache\store;
use MUCRM\engine\http\http;
use Throwable;
use WeakMap;

/**
 * The one place that reports errors (exceptions): report(), the global error handler, the
 * HTTP kernel, and the queue worker all use it.
 *
 *   report($e);                                   // helper
 *   exception_reporter::report($e, ['invoice_id' => 77]);
 *
 * What it does:
 *   - writes to the log (error level) the class, message, file, line, stack
 *     trace (the calls that led to the error), previous exceptions (getPrevious), and the
 *     request method and path; the log adds request_id, trace_id, and user_id;
 *   - the same error (class + file + line) is reported once every
 *     system.log.dedupe_seconds (default 60). The repeated ones are only counted, and the
 *     next report brings that number in 'repeated';
 *   - with system.log.report_to, it also sends over HTTP: a Sentry DSN
 *     (https://key@o1.ingest.sentry.io/123) or a webhook URL, which receives JSON;
 *   - ignores the classes in system.log.dont_report;
 *   - never throws: a failure while reporting goes to PHP's error_log().
 */
final class exception_reporter
{
    /**
     * Exceptions already reported on this request, so the kernel and the global handler do not
     * report the same one twice.
     */
    private static ?WeakMap $reported = null;

    /** Cache used in tests to count repeated errors; null = the real one. */
    private static ?store $store = null;

    /** Maximum number of calls of the stack trace sent to Sentry. */
    private const MAX_FRAMES = 50;

    /** Maximum characters of the stack trace written to the log. */
    private const MAX_TRACE = 16000;

    /**
     * Reports the exception. You can call it anywhere: it never throws an error.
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
     * Tells whether this same exception object was already reported.
     */
    public static function reported(Throwable $exception): bool
    {
        return isset(self::reported_map()[$exception]);
    }

    /**
     * For tests: changes the cache that counts repeated errors (null goes back to the 'exceptions' cache).
     */
    public static function use_store(?store $store): void
    {
        self::$store = $store;
    }

    /**
     * For tests: forgets what was already reported and clears the cache given to use_store().
     */
    public static function flush_for_test(): void
    {
        self::$reported = null;

        if (self::$store !== null && method_exists(self::$store, 'flush')) {
            self::$store->flush();
        }
    }

    /**
     * Does the work of report(): writes to the log and sends over HTTP.
     *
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

    /**
     * Returns the list of exceptions already reported (creates it on the first call).
     *
     * @return WeakMap<Throwable, true>
     */
    private static function reported_map(): WeakMap
    {
        return self::$reported ??= new WeakMap();
    }

    private static function setting(string $key, mixed $default = null): mixed
    {
        return function_exists('config') ? config('system.log.' . $key, $default) : $default;
    }

    /**
     * Tells whether the exception's class, or a parent class, is in system.log.dont_report.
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
     * Tells whether to report this error now or only count it (see dedupe_seconds).
     * When the cache does not work, it always reports.
     *
     * @return array{0: bool, 1: int} [report now?, how many were only counted since the last report]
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
            // The error must be reported even when the cache is down.
            return [true, 0];
        }
    }

    /**
     * Code that identifies the error, made from class, file, and line. The message is left out
     * because it often has ids that change every time.
     */
    public static function fingerprint(Throwable $exception): string
    {
        return sha1(get_class($exception) . '|' . $exception->getFile() . '|' . $exception->getLine());
    }

    /**
     * Collects what goes to the log.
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
     * Returns the method and path of the current request, without the query string (it may hold a token).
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

    // Sending over HTTP

    /**
     * Sends the error to the address in system.log.report_to.
     *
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
     * Reads a Sentry DSN (https://key@host/123 or https://key:secret@host/prefix/123) and returns
     * the address to send to and the X-Sentry-Auth header; null when it is not a DSN.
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
     * Builds the error in Sentry's format (also accepted by GlitchTip and Bugsink).
     *
     * @param array<string, mixed> $details
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public static function sentry_event(Throwable $exception, array $details, array $context): array
    {
        // Sentry wants the first cause at the start and the exception that was thrown at the end.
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
     * Lists the calls that led to the error, from the oldest to the newest (Sentry's order).
     * The last one is the line that threw it.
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
     * Builds the data sent as JSON to a webhook that is not Sentry.
     *
     * @param array<string, mixed> $details
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public static function webhook_payload(Throwable $exception, array $details, array $context): array
    {
        $payload = [
            'event'       => 'exception',
            'app'         => (string) self::config_value('system.name', self::config_value('app.server.name', '')),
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
