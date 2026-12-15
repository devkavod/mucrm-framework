<?php

namespace MUCRM\engine\telemetry;

/**
 * Receives finished spans. With no exporter, the tracer does nothing.
 */
interface span_exporter
{
    /**
     * @param list<span> $spans
     */
    public function export(array $spans): void;
}
