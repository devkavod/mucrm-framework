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
 * PSR-3 levels, from lowest to highest: debug, info, notice, warning, error,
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
     * PSR-3 levels and the weight of each one (the same as Monolog).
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
     * Default sensitive keys: a list item only has to be contained in the key name
     * (password catches new_password and password_confirmation).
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

    /** Active channel for direct static calls. */
    private static string $defaultChannel = self::DEFAULT_CHANNEL;

    /** @var array<string, log_writer> */
    private static array $writers = [];

    /** @var resource|null Stderr driver output swapped in tests. */
    private static $stderr = null;

    /**
     * Returns a fluent writer for the given channel.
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
     * Sanitizes the channel name for use on the filesystem.
     */
    private static function sanitize_channel(string $channel): string
    {
        $channel = strtolower(trim($channel));
        $channel = preg_replace('/[^a-z0-9_\-]/', '_', $channel) ?: self::DEFAULT_CHANNEL;

        return $channel === '' ? self::DEFAULT_CHANNEL : $channel;
    }

    /**
     * Writes an entry on the default channel.
     *
     * @param string $level   PSR-3 level (debug ... emergency).
     * @param string $message Descriptive message for the event.
     * @param array  $context Extra data (optional).
     */
    public static function write(string $level, string $message, array $context = []): void
    {
        self::channel(self::$defaultChannel)->write($level, $message, $context);
    }

    public static function debug(string $message, array $context = []): void
    {
        self::write('debug', $message, $context);
    }

    public static function info(string $message, array $context = []): void
    {
        self::write('info', $message, $context);
    }

    public static function notice(string $message, array $context = []): void
    {
        self::write('notice', $message, $context);
    }

    public static function warning(string $message, array $context = []): void
    {
        self::write('warning', $message, $context);
    }

    public static function error(string $message, array $context = []): void
    {
        self::write('error', $message, $context);
    }

    public static function critical(string $message, array $context = []): void
    {
        self::write('critical', $message, $context);
    }

    public static function alert(string $message, array $context = []): void
    {
        self::write('alert', $message, $context);
    }

    public static function emergency(string $message, array $context = []): void
    {
        self::write('emergency', $message, $context);
    }

    // Configuration

    /**
     * Log configuration with the defaults applied (file, debug, line, 14 days).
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
     * Weight of the level; a name outside PSR-3 counts as info.
     */
    public static function priority(string $level): int
    {
        return self::LEVELS[strtolower($level)] ?? self::LEVELS['info'];
    }

    // Context

    /**
     * request_id, trace_id, and user_id of the current cycle, when they exist.
     *
     * user_id comes from request_context::set('user_id', ...) or from the 'user'
     * guard session, without querying the database (the log must not depend on it).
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
     * Replaces the values of sensitive keys with ***, at any depth.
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
     * Writes to the process stderr (or the output swapped by use_stderr_for_test).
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
     * Tests: the stderr driver writes to this stream (php://memory, for example); null goes back to the real one.
     *
     * @param resource|null $stream
     */
    public static function use_stderr_for_test($stream): void
    {
        self::$stderr = $stream;
    }
}
