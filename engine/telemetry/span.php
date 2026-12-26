<?php

namespace MUCRM\engine\telemetry;

/**
 * A "span": one measured piece of work (a request, a query), with its name, ids, start, end and
 * extra data.
 */
final class span
{
    public float $endNs = 0.0;

    public bool $error = false;

    /**
     * @param array<string, scalar|null> $attributes
     */
    public function __construct(
        public readonly string $name,
        public readonly string $traceId,
        public readonly string $spanId,
        public readonly ?string $parentSpanId,
        public readonly float $startNs,
        public array $attributes = [],
    ) {
    }

    /** How long it took, in milliseconds (until now, if it has not ended). */
    public function duration_ms(): float
    {
        $end = $this->endNs > 0 ? $this->endNs : hrtime(true);

        return round(($end - $this->startNs) / 1_000_000, 3);
    }

    /** @return array<string, mixed> */
    public function to_array(): array
    {
        return [
            'name'           => $this->name,
            'trace_id'       => $this->traceId,
            'span_id'        => $this->spanId,
            'parent_span_id' => $this->parentSpanId,
            'duration_ms'    => $this->duration_ms(),
            'error'          => $this->error,
            'attributes'     => $this->attributes,
        ];
    }
}
