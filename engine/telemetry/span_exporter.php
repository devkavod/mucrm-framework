<?php

namespace MUCRM\engine\telemetry;

/**
 * Receives the finished spans (measured pieces of work) and sends them somewhere. Without one,
 * the tracer measures nothing.
 */
interface span_exporter
{
    /**
     * Receives the spans that ended.
     *
     * @param list<span> $spans
     */
    public function export(array $spans): void;
}
