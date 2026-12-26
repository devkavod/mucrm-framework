<?php

namespace MUCRM\engine\support;

use DateTimeInterface;
use JsonSerializable;
use Throwable;

/**
 * Log for the framework and the application.
 *
 *   log::info('Order created', ['order_id' => 981]);
 *   log::channel('billing')->error('Gateway refused', ['invoice_id' => 77]);
 *
 * Levels, from the least to the most serious (PSR-3 standard): debug, info, notice, warning, error,
 * critical, alert, emergency. Anything below system.log.level is not written.
 *
 * Configuration (config/system.php, log key; everything is optional):
 *
 *   'log' => [
 *       'driver' => 'file',     // file: storage/logs/{channel}.log
 *                               // daily: storage/logs/{channel}-2026-12-13.log, deleting those older than 'days'
 *                               // stderr: the process error output (container, Kubernetes)
 *       'level'  => 'debug',    // minimum level
 *       'format' => 'line',     // line: [2026-12-13T10:00:00] ERROR: message {"context":1}
 *                               // json: one object per line (Datadog, ELK, Loki)
 *       'days'   => 14,         // daily retention (0 = do not delete)
 *       'redact' => ['password', 'token', ...],  // context keys written as ***
 *   ]
 *
 * Every line carries request_id, trace_id, and user_id when they exist.
 */
class log
{
    /** Default channel of the framework. */
    public const DEFAULT_CHANNEL = 'mucrm';

    /**
     * Levels and the number that orders them: a higher number is more serious.
     */
    public const LEVELS = [
        'debug'     => 100,
        'info'      => 200,
        'notice'    => 250,
        'warning'   => 300,
        'error'     => 400,
        'critical'  => 500,
        'alert'     => 550,
        'emergency' => 600,
    ];

    /**
     * Sensitive names used by default. It is enough for the key to contain one of them
     * (password also covers new_password and password_confirmation).
     */
    public const DEFAULT_REDACT = [
        'password',
        'passwd',
        'secret',
        'token',
        'authorization',
        'cookie',
        'api_key',
        'apikey',
        'cpf',
        'card',
        'cvv',
    ];

    /** Text written in place of a sensitive value. */
    public const REDACTED = '***';

    /** Channel used by the static calls (log::info(), log::error()...). */
    private static string $defaultChannel = self::DEFAULT_CHANNEL;

    /** @var array<string, log_writer> */
    private static array $writers = [];

    /** @var resource|null Where the stderr driver writes in tests; null = the real error output. */
    private static $stderr = null;

    /**
     * Returns the object that writes to this channel (its own log file).
     *
     * Usage: log::channel('admin')->info('Panel opened');
     */
    public static function channel(string $channel): log_writer
    {
        $channel = self::sanitize_channel($channel);

        if (!isset(self::$writers[$channel])) {
            self::$writers[$channel] = new log_writer($channel);
        }

        return self::$writers[$channel];
    }

    /**
     * Removes from the channel name what cannot be in a file name.
     */
    private static function sanitize_channel(string $channel): string
    {
        $channel = strtolower(trim($channel));
        $channel = preg_replace('/[^a-z0-9_\-]/', '_', $channel) ?: self::DEFAULT_CHANNEL;

        return $channel === '' ? self::DEFAULT_CHANNEL : $channel;
    }

    /**
     * Writes a message on the default channel.
     *
     * @param string $level   PSR-3 level (debug ... emergency).
     * @param string $message What happened.
     * @param array  $context Extra data (optional).
     */
    public static function write(string $level, string $message, array $context = []): void
    {
        self::channel(self::$defaultChannel)->write($level, $message, $context);
    }

    /** Details that only matter while you are looking for a problem. */
    public static function debug(string $message, array $context = []): void
    {
        self::write('debug', $message, $context);
    }

    /** Normal events (order created, user signed in). */
    public static function info(string $message, array $context = []): void
    {
        self::write('info', $message, $context);
    }

    /** Normal events that deserve attention. */
    public static function notice(string $message, array $context = []): void
    {
        self::write('notice', $message, $context);
    }

    /** Something unexpected that did not stop the work. */
    public static function warning(string $message, array $context = []): void
    {
        self::write('warning', $message, $context);
    }

    /** Something failed, but the application keeps running. */
    public static function error(string $message, array $context = []): void
    {
        self::write('error', $message, $context);
    }

    /** An important part of the application failed. */
    public static function critical(string $message, array $context = []): void
    {
        self::write('critical', $message, $context);
    }

    /** Someone must act right away. */
    public static function alert(string $message, array $context = []): void
    {
        self::write('alert', $message, $context);
    }

    /** The application cannot be used. */
    public static function emergency(string $message, array $context = []): void
    {
        self::write('emergency', $message, $context);
    }

    // Configuration

    /**
     * Returns the log settings; what is missing in config gets the default (file, debug, line, 14 days).
     *
     * @return array{driver: string, level: string, format: string, days: int, redact: list<string>}
     */
    public static function settings(): array
    {
        $config = function_exists('config') ? config('system.log') : null;
        $config = is_array($config) ? $config : [];

        $driver = strtolower(trim((string) ($config['driver'] ?? 'file')));
        $level  = strtolower(trim((string) ($config['level'] ?? 'debug')));
        $format = strtolower(trim((string) ($config['format'] ?? 'line')));
        $redact = $config['redact'] ?? self::DEFAULT_REDACT;

        return [
            'driver' => in_array($driver, ['file', 'daily', 'stderr'], true) ? $driver : 'file',
            'level'  => isset(self::LEVELS[$level]) ? $level : 'debug',
            'format' => $format === 'json' ? 'json' : 'line',
            'days'   => max(0, (int) ($config['days'] ?? 14)),
            'redact' => is_array($redact) ? array_values(array_map('strval', $redact)) : self::DEFAULT_REDACT,
        ];
    }

    /**
     * Returns the number of the level, to compare two levels. An unknown name counts as info.
     */
    public static function priority(string $level): int
    {
        return self::LEVELS[strtolower($level)] ?? self::LEVELS['info'];
    }

    // Context

    /**
     * Returns request_id, trace_id, and user_id of the current request or job, when they exist.
     *
     * user_id comes from request_context::set('user_id', ...) or from the 'user'
     * guard session. The database is not used: the log must work even when it is down.
     *
     * @return array<string, string|int>
     */
    public static function ambient(): array
    {
        $ids = [];

        $requestId = request_context::id();

        if ($requestId !== null) {
            $ids['request_id'] = $requestId;
        }

        $span = class_exists(\MUCRM\engine\telemetry\tracer::class) ? \MUCRM\engine\telemetry\tracer::current() : null;

        if ($span !== null) {
            $ids['trace_id'] = $span->traceId;
        }

        $userId = request_context::get('user_id');

        if ($userId === null && session_status() === PHP_SESSION_ACTIVE) {
            $userId = $_SESSION['user_id'] ?? null;
        }

        if (is_int($userId) || (is_string($userId) && $userId !== '')) {
            $ids['user_id'] = $userId;
        }

        return $ids;
    }

    /**
     * Replaces the values of sensitive keys with ***, also inside nested arrays.
     *
     * @param array<array-key, mixed> $context
     * @param list<string>|null       $keys Key list; null uses system.log.redact.
     * @return array<array-key, mixed>
     */
    public static function redact(array $context, ?array $keys = null): array
    {
        $keys ??= self::settings()['redact'];
        $keys = array_values(array_filter(array_map(
            static fn ($key): string => strtolower(trim((string) $key)),
            $keys
        )));

        return self::redact_level($context, $keys);
    }

    /**
     * Does the work of redact() on one level of the array and calls itself for the next.
     *
     * @param array<array-key, mixed> $context
     * @param list<string>            $keys
     * @return array<array-key, mixed>
     */
    private static function redact_level(array $context, array $keys): array
    {
        foreach ($context as $name => $value) {
            if (is_string($name) && self::is_sensitive($name, $keys)) {
                $context[$name] = self::REDACTED;

                continue;
            }

            if (is_array($value)) {
                $context[$name] = self::redact_level($value, $keys);
            }
        }

        return $context;
    }

    /**
     * Tells whether the key name contains one of the sensitive names.
     *
     * @param list<string> $keys
     */
    private static function is_sensitive(string $name, array $keys): bool
    {
        $name = strtolower($name);

        foreach ($keys as $key) {
            if (str_contains($name, $key)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Prepares the values of a database query for the log. redact() cannot help here because the
     * values have no name, and one may be a password hash or a document number. So the text is
     * written only with system.debug on; otherwise, just the type and size ('string(11)', 'int').
     *
     * @param array<array-key, mixed> $bindings
     * @return array<array-key, mixed>
     */
    public static function bindings(array $bindings): array
    {
        if (function_exists('config') && config('system.debug')) {
            return $bindings;
        }

        return array_map(
            static fn (mixed $value): string => is_string($value) ? 'string(' . strlen($value) . ')' : get_debug_type($value),
            $bindings
        );
    }

    /**
     * Makes the context ready for JSON: an exception becomes class, message, file, and line;
     * a date becomes ISO text; an object with __toString becomes text; other objects, the class name.
     *
     * @param array<array-key, mixed> $context
     * @return array<array-key, mixed>
     */
    public static function normalize(array $context, int $depth = 0): array
    {
        foreach ($context as $name => $value) {
            $context[$name] = self::normalize_value($value, $depth);
        }

        return $context;
    }

    private static function normalize_value(mixed $value, int $depth): mixed
    {
        if ($depth > 8) {
            return '[profundidade máxima]';
        }

        return match (true) {
            is_array($value)                     => self::normalize($value, $depth + 1),
            $value instanceof Throwable          => [
                'class'   => get_class($value),
                'message' => $value->getMessage(),
                'file'    => $value->getFile(),
                'line'    => $value->getLine(),
            ],
            $value instanceof DateTimeInterface  => $value->format(DateTimeInterface::ATOM),
            $value instanceof JsonSerializable   => self::normalize_value($value->jsonSerialize(), $depth + 1),
            is_object($value) && method_exists($value, '__toString') => (string) $value,
            is_object($value)                    => '[' . get_class($value) . ']',
            is_resource($value)                  => '[resource]',
            default                              => $value,
        };
    }

    // Stderr output

    /**
     * Writes a line to the error output of the process (stderr), or to the one set by use_stderr_for_test().
     */
    public static function write_stderr(string $line): void
    {
        $stream = self::$stderr;

        if ($stream === null) {
            $stream = defined('STDERR') ? STDERR : fopen('php://stderr', 'wb');
        }

        if (is_resource($stream)) {
            fwrite($stream, $line);
        }
    }

    /**
     * For tests: the stderr driver writes to this stream (php://memory, for example); null goes
     * back to the real one.
     *
     * @param resource|null $stream
     */
    public static function use_stderr_for_test($stream): void
    {
        self::$stderr = $stream;
    }
}
