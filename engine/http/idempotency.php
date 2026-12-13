<?php

namespace MUCRM\engine\http;

use MUCRM\engine\cache\cache_manager;
use MUCRM\engine\cache\store;

/**
 * Gravação e leitura de respostas idempotentes (cabeçalho Idempotency-Key).
 * Usado pelo middleware idempotency; o store é o do cache.
 */
final class idempotency
{
    public const HEADER = 'Idempotency-Key';

    private static ?string $activeKey = null;

    private static ?string $fingerprint = null;

    private static ?store $store = null;

    private static bool $buffering = false;

    /** Resposta 5xx desta chave não fica gravada (webhook: o remetente tenta de novo). */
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
     * Impressão do pedido: método + path + corpo.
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
     * Marca a chave como em andamento. false se outra requisição já a usa.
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

        // Buffer só em HTTP real (não no CLI / PHPUnit).
        if (PHP_SAPI !== 'cli' && !self::$buffering) {
            ob_start();
            self::$buffering = true;
            register_shutdown_function([self::class, 'finish']);
        }

        return true;
    }

    /**
     * Persiste a resposta capturada (shutdown). O test_case passa o corpo que ele
     * capturou: no teste não há o buffer nem o shutdown.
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
            // Falhou do nosso lado: a próxima tentativa do remetente processa de novo.
            self::store()->forget(self::cache_key(self::$activeKey));
        } else {
            self::store()->set_seconds(self::cache_key(self::$activeKey), $record, 86400);
        }

        self::$activeKey   = null;
        self::$fingerprint = null;
        self::$retryOnServerError = false;
    }

    /**
     * Reenvia uma resposta já gravada.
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
