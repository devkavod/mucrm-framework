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

    public static function set_exporter(?span_exporter $exporter): void
    {
        self::$exporter = $exporter;

        if ($exporter === null) {
            self::$stack = [];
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

        $span = new span(
            $name,
            self::trace_id(),
            self::new_id(16),
            $parent?->spanId,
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
