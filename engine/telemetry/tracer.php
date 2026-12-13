<?php

namespace MUCRM\engine\telemetry;

use MUCRM\engine\support\request_context;

/**
 * Ganchos de span do motor. Sem exportador, start/end são no-op baratos.
 *
 *   tracer::set_exporter(new array_exporter());
 *   $root = tracer::start('http.request');
 *   ...
 *   tracer::end($root);
 */
final class tracer
{
    public const HEADER_TRACEPARENT = 'traceparent';

    private static ?span_exporter $exporter = null;

    /** @var list<span> */
    private static array $stack = [];

    /** Trace de quem chamou (cabeçalho traceparent recebido): [trace_id, span_id]. */
    private static ?array $remote = null;

    public static function set_exporter(?span_exporter $exporter): void
    {
        self::$exporter = $exporter;

        if ($exporter === null) {
            self::$stack  = [];
            self::$remote = null;
        }
    }

    public static function exporter(): ?span_exporter
    {
        return self::$exporter;
    }

    public static function enabled(): bool
    {
        return self::$exporter !== null;
    }

    public static function flush_for_test(): void
    {
        self::$exporter = null;
        self::$stack    = [];
        self::$remote   = null;
    }

    /**
     * Continua o trace de quem chamou: o kernel passa o cabeçalho traceparent recebido
     * (W3C, 00-{trace_id}-{span_id}-{flags}). O span raiz da requisição usa o mesmo
     * trace_id e fica como filho do span de quem chamou. Cabeçalho ausente ou inválido:
     * começa um trace novo e devolve false.
     */
    public static function continue_from(?string $traceparent): bool
    {
        self::$remote = $traceparent !== null ? self::parse_traceparent($traceparent) : null;

        return self::$remote !== null;
    }

    /** Esquece o trace recebido (fim da requisição). */
    public static function forget_remote(): void
    {
        self::$remote = null;
    }

    /**
     * [trace_id, span_id] de um traceparent válido, ou null. Recusa versão ff, ids
     * zerados e tamanhos errados, como manda a especificação.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function parse_traceparent(string $traceparent): ?array
    {
        $traceparent = strtolower(trim($traceparent));

        if (preg_match('/^([0-9a-f]{2})-([0-9a-f]{32})-([0-9a-f]{16})-([0-9a-f]{2})(-.*)?$/', $traceparent, $m) !== 1) {
            return null;
        }

        // Versão 00 não admite nada depois das flags; ff é inválida.
        if ($m[1] === 'ff' || ($m[1] === '00' && isset($m[5]) && $m[5] !== '')) {
            return null;
        }

        if ($m[2] === str_repeat('0', 32) || $m[3] === str_repeat('0', 16)) {
            return null;
        }

        return [$m[2], $m[3]];
    }

    /**
     * @param array<string, scalar|null> $attributes
     */
    public static function start(string $name, array $attributes = []): ?span
    {
        if (!self::enabled()) {
            return null;
        }

        $parent = self::$stack === [] ? null : self::$stack[array_key_last(self::$stack)];

        // O primeiro span da requisição é filho do span de quem chamou (traceparent).
        $parentId = $parent?->spanId ?? self::$remote[1] ?? null;

        $span = new span(
            $name,
            self::trace_id(),
            self::new_id(16),
            $parentId,
            (float) hrtime(true),
            $attributes,
        );

        self::$stack[] = $span;

        return $span;
    }

    /**
     * @param array<string, scalar|null> $attributes
     */
    public static function end(?span $span, array $attributes = []): void
    {
        if ($span === null || !self::enabled()) {
            return;
        }

        $span->endNs = (float) hrtime(true);

        foreach ($attributes as $key => $value) {
            $span->attributes[$key] = $value;
        }

        // Remove do stack (o mais recente com este span_id).
        for ($i = count(self::$stack) - 1; $i >= 0; $i--) {
            if (self::$stack[$i]->spanId === $span->spanId) {
                array_splice(self::$stack, $i, 1);
                break;
            }
        }

        self::$exporter?->export([$span]);
    }

    /**
     * Executa o callback dentro de um span (ou direto, se desligado).
     *
     * @template T
     * @param array<string, scalar|null> $attributes
     * @param callable(): T $callback
     * @return T
     */
    public static function measure(string $name, callable $callback, array $attributes = []): mixed
    {
        $span = self::start($name, $attributes);

        try {
            $result = $callback();
            self::end($span);

            return $result;
        } catch (\Throwable $e) {
            if ($span !== null) {
                $span->error = true;
                self::end($span, ['exception.message' => $e->getMessage()]);
            }

            throw $e;
        }
    }

    public static function current(): ?span
    {
        return self::$stack === [] ? null : self::$stack[array_key_last(self::$stack)];
    }

    /**
     * Cabeçalho W3C traceparent para propagar no cURL.
     */
    public static function traceparent(): ?string
    {
        $current = self::current();

        if ($current === null) {
            return null;
        }

        return '00-' . $current->traceId . '-' . $current->spanId . '-01';
    }

    private static function trace_id(): string
    {
        if (self::$remote !== null) {
            return self::$remote[0];
        }

        $requestId = request_context::id();

        if (is_string($requestId) && $requestId !== '') {
            // 32 hex a partir do request_id (estável no ciclo).
            return substr(hash('sha256', $requestId), 0, 32);
        }

        $existing = self::$stack[0]->traceId ?? null;

        if (is_string($existing)) {
            return $existing;
        }

        return self::new_id(32);
    }

    private static function new_id(int $hexLength): string
    {
        return bin2hex(random_bytes(max(1, intdiv($hexLength, 2))));
    }
}
