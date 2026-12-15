<?php

namespace MUCRM\engine\http;

use MUCRM\engine\cache\cache_manager;
use MUCRM\engine\cache\store;

/**
 * Stores and reads idempotent responses (Idempotency-Key header).
 * Used by the idempotency middleware; the store is the cache store.
 */
final class idempotency
{
    public const HEADER = 'Idempotency-Key';

    private static ?string $activeKey = null;

    private static ?string $fingerprint = null;

    private static ?store $store = null;

    private static bool $buffering = false;

    /** A 5xx response for this key is not stored (webhook: the sender tries again). */
    private static bool $retryOnServerError = false;

    public static function store(): store
    {
        return self::$store ??= cache_manager::store('idempotency');
    }

    public static function set_store(?store $store): void
    {
        self::$store = $store;
    }

    public static function flush_for_test(): void
    {
        self::$activeKey   = null;
        self::$fingerprint = null;
        self::$store       = null;
        self::$buffering   = false;
        self::$retryOnServerError = false;
    }

    public static function cache_key(string $idempotencyKey): string
    {
        return 'idempotency:' . hash('sha256', $idempotencyKey);
    }

    /**
     * Fingerprint of the request: method + path + body.
     */
    public static function fingerprint(string $method, string $path, string $body): string
    {
        return hash('sha256', strtoupper($method) . "\n" . $path . "\n" . $body);
    }

    /**
     * @return array{status: string, fingerprint?: string, code?: int, body?: string, headers?: array<string, string>}|null
     */
    public static function get(string $idempotencyKey): ?array
    {
        $raw = self::store()->get(self::cache_key($idempotencyKey));

        return is_array($raw) ? $raw : null;
    }

    /**
     * Marks the key as in progress. false if another request already holds it.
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

        // Buffer only on real HTTP (not in the CLI / PHPUnit).
        if (PHP_SAPI !== 'cli' && !self::$buffering) {
            ob_start();
            self::$buffering = true;
            register_shutdown_function([self::class, 'finish']);
        }

        return true;
    }

    /**
     * Stores the captured response (shutdown). test_case passes the body it
     * captured: a test has neither the buffer nor the shutdown.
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
                $headers[trim($name)] = trim($value);
            }
        }

        $record = [
            'status'      => 'completed',
            'fingerprint' => self::$fingerprint,
            'code'        => headers::status_code() ?: 200,
            'body'        => $body,
            'headers'     => $headers,
        ];

        if (self::$retryOnServerError && $record['code'] >= 500) {
            // Failed on our side: the sender's next attempt is processed again.
            self::store()->forget(self::cache_key(self::$activeKey));
        } else {
            self::store()->set_seconds(self::cache_key(self::$activeKey), $record, 86400);
        }

        self::$activeKey   = null;
        self::$fingerprint = null;
        self::$retryOnServerError = false;
    }

    /**
     * Sends a response that was already stored.
     *
     * @param array{code?: int, body?: string, headers?: array<string, string>} $record
     */
    public static function replay(array $record): never
    {
        $code = (int) ($record['code'] ?? 200);

        if (!headers::sent()) {
            status::send($code);

            foreach ($record['headers'] ?? [] as $name => $value) {
                if (strcasecmp((string) $name, 'Transfer-Encoding') === 0) {
                    continue;
                }

                headers::set($name . ': ' . $value);
            }

            headers::set('Idempotent-Replayed: true');
        }

        echo (string) ($record['body'] ?? '');

        \MUCRM\engine\core\kernel::terminate();
    }
}
