<?php

namespace MUCRM\engine\telemetry;

use MUCRM\engine\support\request_context;

/**
 * Measures the steps of a request. Each step is a "span", and the steps of the same request form
 * a "trace". Without an exporter to receive them, start() and end() do nothing.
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

    /** Is the exporter working now? What it does (a query, an HTTP call) is not measured. */
    private static bool $exporting = false;

    /** @var list<span> Spans still open; the last one is the current step. */
    private static array $stack = [];

    /** Trace of who called us (it came in the traceparent header): [trace_id, span_id]. */
    private static ?array $remote = null;

    /** Sets who receives the spans; null turns the tracer off. */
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

    /** Is there an exporter? */
    public static function enabled(): bool
    {
        return self::$exporter !== null;
    }

    /** Tests: turns the tracer off and forgets the open spans. */
    public static function flush_for_test(): void
    {
        self::$exporter = null;
        self::$stack    = [];
        self::$remote   = null;
    }

    /**
     * Joins the trace of who called us, using the traceparent header of the request (W3C standard,
     * 00-{trace_id}-{span_id}-{flags}). The spans of this request then appear inside the caller's
     * trace. Without the header, or with a wrong one, a new trace starts and it returns false.
     */
    public static function continue_from(?string $traceparent): bool
    {
        self::$remote = $traceparent !== null ? self::parse_traceparent($traceparent) : null;

        return self::$remote !== null;
    }

    /** Forgets the caller's trace (end of the request). */
    public static function forget_remote(): void
    {
        self::$remote = null;
    }

    /**
     * [trace_id, span_id] of a traceparent header, or null when it does not follow the standard:
     * version ff, ids with only zeros or with the wrong length.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function parse_traceparent(string $traceparent): ?array
    {
        $traceparent = strtolower(trim($traceparent));

        if (preg_match('/^([0-9a-f]{2})-([0-9a-f]{32})-([0-9a-f]{16})-([0-9a-f]{2})(-.*)?$/', $traceparent, $m) !== 1) {
            return null;
        }

        // Version 00 allows nothing after the flags; ff is invalid.
        if ($m[1] === 'ff' || ($m[1] === '00' && isset($m[5]) && $m[5] !== '')) {
            return null;
        }

        if ($m[2] === str_repeat('0', 32) || $m[3] === str_repeat('0', 16)) {
            return null;
        }

        return [$m[2], $m[3]];
    }

    /**
     * Starts a span inside the current one. Returns null when the tracer is off.
     *
     * @param array<string, scalar|null> $attributes
     */
    public static function start(string $name, array $attributes = []): ?span
    {
        if (!self::enabled() || self::$exporting) {
            return null;
        }

        $parent = self::$stack === [] ? null : self::$stack[array_key_last(self::$stack)];

        // The first span of the request goes inside the caller's span, when there is one.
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
     * Ends the span and gives it to the exporter.
     *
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

        // Take it off the list of open spans, searching from the newest.
        for ($i = count(self::$stack) - 1; $i >= 0; $i--) {
            if (self::$stack[$i]->spanId === $span->spanId) {
                array_splice(self::$stack, $i, 1);
                break;
            }
        }

        self::$exporting = true;

        try {
            self::$exporter?->export([$span]);
        } catch (\Throwable $e) {
            // Measuring must never break the page.
            \MUCRM\engine\support\log::warning('tracer: ' . $e->getMessage());
        } finally {
            self::$exporting = false;
        }
    }

    /** The address without what comes after "?" and without user and password: they may hold secrets. */
    public static function without_query(string $url): string
    {
        return (string) preg_replace('~^([a-z][a-z0-9+.-]*://)[^/@]*@~i', '$1', explode('?', $url, 2)[0]);
    }

    /**
     * Runs the function inside a span and returns its result (when the tracer is off, only runs it).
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

    /** The open span, or null. */
    public static function current(): ?span
    {
        return self::$stack === [] ? null : self::$stack[array_key_last(self::$stack)];
    }

    /**
     * Value of the traceparent header to send in HTTP calls, so the other system joins this trace.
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
            // 32 characters made from the request_id: the same during the whole request.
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
