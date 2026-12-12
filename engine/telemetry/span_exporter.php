<?php

namespace MUCRM\engine\telemetry;

/**
 * Quem recebe spans terminados. Sem exportador, o tracer não faz nada.
 */
interface span_exporter
{
    /**
     * @param list<span> $spans
     */
    public function export(array $spans): void;
}
