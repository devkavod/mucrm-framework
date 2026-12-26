<?php

namespace MUCRM\engine\telemetry;

/**
 * Keeps the measured stretches (spans) in memory, for tests.
 */
final class array_exporter implements span_exporter
{
    /** @var list<span> */
    public array $spans = [];

    /** Adds the finished spans to the list. */
    public function export(array $spans): void
    {
        foreach ($spans as $span) {
            $this->spans[] = $span;
        }
    }

    /** Empties the list. */
    public function clear(): void
    {
        $this->spans = [];
    }

    /**
     * The kept spans with this name.
     *
     * @return list<span>
     */
    public function named(string $name): array
    {
        return array_values(array_filter(
            $this->spans,
            static fn (span $s): bool => $s->name === $name
        ));
    }
}
