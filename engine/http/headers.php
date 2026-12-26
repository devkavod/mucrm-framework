<?php

namespace MUCRM\engine\http;

/**
 * Response headers, status, and cookies, in one place.
 *
 * On a real request, each method calls the PHP function (header(), setcookie(),
 * headers_list()...). In a feature test (testing\test_case), the kernel runs inside
 * PHPUnit: headers are stored here for the test to check, because in the CLI PHP
 * drops header() and already treats the headers as sent.
 *
 *   headers::set('Content-Type: application/json');
 *   headers::set('Location: /customers', true, 302);
 *   headers::cookie('remember', 'yes', ['path' => '/']);
 */
final class headers
{
    /** Storing in memory (test) instead of sending. */
    private static bool $capturing = false;

    /** @var list<string> "Name: value" lines, in order. */
    private static array $lines = [];

    private static int $status = 200;

    /** @var array<string, array{value: string, options: array<string, mixed>}> */
    private static array $cookies = [];

    /** Starts storing in memory, from scratch (one test request). */
    public static function capture(): void
    {
        self::$capturing = true;
        self::$lines     = [];
        self::$status    = 200;
        self::$cookies   = [];
    }

    /** Goes back to sending through PHP. */
    public static function release(): void
    {
        self::$capturing = false;
        self::$lines     = [];
        self::$status    = 200;
        self::$cookies   = [];
    }

    /** Are the headers being stored in memory (test) instead of sent? */
    public static function capturing(): bool
    {
        return self::$capturing;
    }

    /**
     * Works like PHP's header(): "HTTP/1.1 404 Not Found" sets the status; $replace = false adds
     * another line with the same name; $code > 0 sets the status.
     */
    public static function set(string $line, bool $replace = true, int $code = 0): void
    {
        if (!self::$capturing) {
            header($line, $replace, $code);

            return;
        }

        if (preg_match('~^HTTP/\S+\s+(\d{3})~i', $line, $match)) {
            self::$status = (int) $match[1];

            return;
        }

        $name = trim(explode(':', $line, 2)[0]);

        if ($replace) {
            self::forget($name);
        }

        self::$lines[] = $name . ': ' . ltrim((string) (explode(':', $line, 2)[1] ?? ''));

        if ($code > 0) {
            self::$status = $code;
        } elseif (strcasecmp($name, 'Location') === 0 && self::$status !== 201 && (self::$status < 300 || self::$status >= 400)) {
            // Like PHP: a Location header makes the status 302, unless it is already 201 or 3xx.
            self::$status = 302;
        }
    }

    /** Removes a header; with no name, removes all of them. */
    public static function remove(?string $name = null): void
    {
        if (!self::$capturing) {
            $name === null ? header_remove() : header_remove($name);

            return;
        }

        if ($name === null) {
            self::$lines   = [];
            self::$cookies = [];

            return;
        }

        self::forget($name);

        if (strcasecmp($name, 'Set-Cookie') === 0) {
            self::$cookies = [];
        }
    }

    /** @return list<string> Every header of the response, as "Name: value". */
    public static function all(): array
    {
        if (!self::$capturing) {
            return headers_list();
        }

        $lines = self::$lines;

        foreach (self::$cookies as $name => $cookie) {
            $lines[] = 'Set-Cookie: ' . $name . '=' . rawurlencode($cookie['value']);
        }

        return $lines;
    }

    /** Header value (the last one with that name), or null. */
    public static function get(string $name): ?string
    {
        $found = null;

        foreach (self::all() as $line) {
            [$lineName, $value] = array_pad(explode(':', $line, 2), 2, '');

            if (strcasecmp(trim($lineName), $name) === 0) {
                $found = trim($value);
            }
        }

        return $found;
    }

    /** Current status code of the response. */
    public static function status_code(): int
    {
        if (!self::$capturing) {
            $code = http_response_code();

            return is_int($code) ? $code : 200;
        }

        return self::$status;
    }

    /** Sets the status code of the response. */
    public static function status(int $code): void
    {
        if (!self::$capturing) {
            http_response_code($code);

            return;
        }

        self::$status = $code;
    }

    /** Did PHP already send the headers? Always false while storing in memory. */
    public static function sent(): bool
    {
        return !self::$capturing && headers_sent();
    }

    /**
     * Sends a cookie, with the same options as PHP's setcookie() (expires, path, domain, secure,
     * httponly, samesite).
     *
     * @param array<string, mixed> $options
     */
    public static function cookie(string $name, string $value, array $options = []): void
    {
        if (!self::$capturing) {
            setcookie($name, $value, $options);

            return;
        }

        self::$cookies[$name] = ['value' => $value, 'options' => $options];
    }

    /**
     * Cookies stored on this response (tests only).
     *
     * @return array<string, array{value: string, options: array<string, mixed>}>
     */
    public static function cookies(): array
    {
        return self::$cookies;
    }

    private static function forget(string $name): void
    {
        self::$lines = array_values(array_filter(
            self::$lines,
            static fn (string $line): bool => strcasecmp(trim(explode(':', $line, 2)[0]), $name) !== 0
        ));
    }
}
