<?php

namespace MUCRM\engine\http;

use MUCRM\engine\cache\cache_manager;
use MUCRM\engine\cache\store;

/**
 * Stores the response of requests sent with the Idempotency-Key header, so a repeated request
 * gets the same response instead of running twice. Used by the idempotency middleware; the
 * responses stay in the cache.
 */
final class idempotency
{
    public const HEADER = 'Idempotency-Key';

    private static ?string $activeKey = null;

    private static ?string $fingerprint = null;

    private static ?store $store = null;

    private static bool $buffering = false;

    /** When true, a 5xx response is not stored, so the next attempt runs again (webhooks use it). */
    private static bool $retryOnServerError = false;

    /**
     * Answers that do not mean the operation was done (sign in again, wait, try later). They are
     * not stored, so the next attempt with the same key runs normally.
     */
    private const NOT_STORED = [401, 408, 419, 425, 429];

    /** Headers that belong to one person or one moment: they are not sent again with a repeat. */
    private const NOT_REPEATED = ['set-cookie', 'transfer-encoding', 'content-length', 'date'];

    /** Is this request already registered under a key? */
    public static function in_progress(): bool
    {
        return self::$activeKey !== null;
    }

    /** Cache store where the responses are kept. */
    public static function store(): store
    {
        return self::$store ??= cache_manager::store('idempotency');
    }

    /** Uses another store (tests); null goes back to the 'idempotency' store. */
    public static function set_store(?store $store): void
    {
        self::$store = $store;
    }

    /** Tests: forgets everything about the current request. */
    public static function flush_for_test(): void
    {
        self::$activeKey   = null;
        self::$fingerprint = null;
        self::$store       = null;
        self::$buffering   = false;
        self::$retryOnServerError = false;
    }

    /** Cache key for an Idempotency-Key (a hash, so any text works as a key). */
    public static function cache_key(string $idempotencyKey): string
    {
        return 'idempotency:' . hash('sha256', $idempotencyKey);
    }

    /**
     * Hash of the method, path and body. It shows whether a repeated key came with the same request.
     */
    public static function fingerprint(string $method, string $path, string $body): string
    {
        return hash('sha256', strtoupper($method) . "\n" . $path . "\n" . $body);
    }

    /**
     * What is stored for the key: still running, or finished with its response. null when there is nothing.
     *
     * @return array{status: string, fingerprint?: string, code?: int, body?: string, headers?: array<string, string>}|null
     */
    public static function get(string $idempotencyKey): ?array
    {
        $raw = self::store()->get(self::cache_key($idempotencyKey));

        return is_array($raw) ? $raw : null;
    }

    /**
     * Marks the key as in progress. Returns false if another request already has it.
     */
    public static function begin(string $idempotencyKey, string $fingerprint, int $ttl = 86400, bool $retryOnServerError = false): bool
    {
        $payload = [
            'status'      => 'pending',
            'fingerprint' => $fingerprint,
        ];

        if (!self::store()->add_seconds(self::cache_key($idempotencyKey), $payload, $ttl)) {
            return false;
        }

        self::$activeKey   = $idempotencyKey;
        self::$fingerprint = $fingerprint;
        self::$retryOnServerError = $retryOnServerError;

        // Capture the output only on a real HTTP request (not on the command line or in PHPUnit).
        if (PHP_SAPI !== 'cli' && !self::$buffering) {
            ob_start();
            self::$buffering = true;
            register_shutdown_function([self::class, 'finish']);
        }

        return true;
    }

    /**
     * Stores the response when the script ends. In tests, test_case calls it and passes the body
     * it captured.
     */
    public static function finish(?string $capturedBody = null): void
    {
        if (self::$activeKey === null) {
            return;
        }

        $body = $capturedBody ?? '';

        if ($capturedBody === null && self::$buffering && ob_get_level() > 0) {
            $body = (string) ob_get_contents();
            ob_end_flush();
            self::$buffering = false;
        }

        $headers = [];

        foreach (headers::all() as $line) {
            if (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);

                if (!in_array(strtolower(trim($name)), self::NOT_REPEATED, true)) {
                    $headers[trim($name)] = trim($value);
                }
            }
        }

        $record = [
            'status'      => 'completed',
            'fingerprint' => self::$fingerprint,
            'code'        => headers::status_code() ?: 200,
            'body'        => $body,
            'headers'     => $headers,
        ];

        // The cache stores JSON, which cannot hold a PDF or an image: they go in as base64 text.
        if (preg_match('//u', $body) !== 1) {
            $record['body']   = base64_encode($body);
            $record['base64'] = true;
        }

        if (in_array($record['code'], self::NOT_STORED, true) || (self::$retryOnServerError && $record['code'] >= 500)) {
            // The operation was not done: forget the key, so the next attempt runs.
            self::store()->forget(self::cache_key(self::$activeKey));
        } else {
            self::store()->set_seconds(self::cache_key(self::$activeKey), $record, 86400);
        }

        self::$activeKey   = null;
        self::$fingerprint = null;
        self::$retryOnServerError = false;
    }

    /**
     * Sends the stored response again.
     *
     * @param array{code?: int, body?: string, base64?: bool, headers?: array<string, string>} $record
     */
    public static function replay(array $record): never
    {
        $code = (int) ($record['code'] ?? 200);

        if (!headers::sent()) {
            status::send($code);

            foreach ($record['headers'] ?? [] as $name => $value) {
                if (in_array(strtolower((string) $name), self::NOT_REPEATED, true)) {
                    continue;
                }

                headers::set($name . ': ' . $value);
            }

            headers::set('Idempotent-Replayed: true');
        }

        $body = (string) ($record['body'] ?? '');

        echo empty($record['base64']) ? $body : base64_decode($body);

        \MUCRM\engine\core\kernel::terminate();
    }
}
