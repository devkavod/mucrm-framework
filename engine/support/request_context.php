<?php

namespace MUCRM\engine\support;

/**
 * Context for one cycle: the request id and whatever the kernel hangs on it.
 * Opens in handle_request, in the worker when a job is restored, and closes at the end.
 * The log, the queue, and the HTTP client read it on their own — the app does not have to pass it.
 *
 *   request_context::id();           // string|null
 *   request_id();                    // helper
 *   request_context::set('user_id', 7);
 */
final class request_context
{
    public const HEADER = 'X-Request-ID';

    /** @var array<string, mixed>|null */
    private static ?array $bag = null;

    /**
     * Opens the context. Without $id, reuses the incoming header or generates a new one.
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

    /** Closes the context of the current cycle. */
    public static function end(): void
    {
        self::$bag = null;
    }

    public static function active(): bool
    {
        return self::$bag !== null;
    }

    public static function id(): ?string
    {
        $id = self::$bag['request_id'] ?? null;

        return is_string($id) && $id !== '' ? $id : null;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        if (self::$bag === null) {
            return $default;
        }

        return array_key_exists($key, self::$bag) ? self::$bag[$key] : $default;
    }

    public static function set(string $key, mixed $value): void
    {
        if (self::$bag === null) {
            self::start();
        }

        self::$bag[$key] = $value;
    }

    /** @return array<string, mixed> */
    public static function all(): array
    {
        return self::$bag ?? [];
    }

    /**
     * Adds request_id to the log context array, without overwriting one that was passed in.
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

    public static function generate_id(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * Reads X-Request-ID (or X-Correlation-ID) from the current request.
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
