<?php

namespace MUCRM\engine\support;

/**
 * Contexto de um ciclo: o ID da requisição e o que o kernel pendurar nele.
 * Abre no handle_request, no worker ao restaurar o job, e fecha no fim.
 * O log, a fila e o cliente HTTP leem sozinhos — o app não precisa passar.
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
     * Abre o contexto. Sem $id, reaproveita o cabeçalho de entrada ou gera um novo.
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

    /** Fecha o contexto do ciclo atual. */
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
     * Inclui request_id no array de contexto do log, sem sobrescrever se já veio na mão.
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
     * Lê X-Request-ID (ou X-Correlation-ID) da requisição atual.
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
