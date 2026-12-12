<?php

namespace MUCRM\engine\telemetry;

/**
 * Exportador em memória para testes.
 */
final class array_exporter implements span_exporter
{
    /** @var list<span> */
    public array $spans = [];

    public function export(array $spans): void
    {
        foreach ($spans as $span) {
            $this->spans[] = $span;
        }
    }

    public function clear(): void
    {
        $this->spans = [];
    }

    /**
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
