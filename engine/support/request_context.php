<?php

namespace MUCRM\engine\support;

/**
 * Keeps data about the current request or job while it runs: the request id, the user id...
 *
 * It starts when the kernel receives a request, or when the worker takes a job, and ends with
 * it. The log, the queue, and the HTTP client read it by themselves.
 *
 *   request_context::id();           // string|null
 *   request_id();                    // helper
 *   request_context::set('user_id', 7);
 */
final class request_context
{
    public const HEADER = 'X-Request-ID';

    /** @var array<string, mixed>|null Stored values; null when no request or job is running. */
    private static ?array $bag = null;

    /**
     * Starts the context. Without $id, uses the one that came in the request header or creates a new one.
     */
    public static function start(?string $id = null): void
    {
        $resolved = $id;

        if ($resolved === null || $resolved === '') {
            $resolved = self::incoming_id() ?? self::generate_id();
        }

        self::$bag = [
            'request_id' => $resolved,
        ];
    }

    /** Ends the context and forgets its values. */
    public static function end(): void
    {
        self::$bag = null;
    }

    /** Tells whether a context was started. */
    public static function active(): bool
    {
        return self::$bag !== null;
    }

    /** Returns the id of this request, or null outside a request or job. */
    public static function id(): ?string
    {
        $id = self::$bag['request_id'] ?? null;

        return is_string($id) && $id !== '' ? $id : null;
    }

    /** Reads one value, or $default when it does not exist. */
    public static function get(string $key, mixed $default = null): mixed
    {
        if (self::$bag === null) {
            return $default;
        }

        return array_key_exists($key, self::$bag) ? self::$bag[$key] : $default;
    }

    /** Stores a value. Starts the context if there is none. */
    public static function set(string $key, mixed $value): void
    {
        if (self::$bag === null) {
            self::start();
        }

        self::$bag[$key] = $value;
    }

    /**
     * Returns all the values.
     *
     * @return array<string, mixed>
     */
    public static function all(): array
    {
        return self::$bag ?? [];
    }

    /**
     * Adds request_id to the log data, unless the caller already gave one.
     *
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public static function merge_into(array $context): array
    {
        $id = self::id();

        if ($id !== null && !array_key_exists('request_id', $context)) {
            $context['request_id'] = $id;
        }

        return $context;
    }

    /** Creates a new random id (32 characters). */
    public static function generate_id(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * Returns the id that came in the X-Request-ID (or X-Correlation-ID) header, or null. An id
     * with strange characters or longer than 128 is ignored.
     */
    public static function incoming_id(): ?string
    {
        $candidates = [
            $_SERVER['HTTP_X_REQUEST_ID'] ?? null,
            $_SERVER['HTTP_X_CORRELATION_ID'] ?? null,
        ];

        foreach ($candidates as $value) {
            if (!is_string($value)) {
                continue;
            }

            $value = trim($value);

            if ($value !== '' && strlen($value) <= 128 && preg_match('/^[A-Za-z0-9._\-]+$/', $value)) {
                return $value;
            }
        }

        return null;
    }
}
