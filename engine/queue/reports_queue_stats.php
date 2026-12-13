<?php

namespace MUCRM\engine\queue;

/**
 * Driver de fila que sabe dizer quantos jobs esperam e há quanto tempo. Os drivers
 * database e redis implementam; /up (checagem queue) e /metrics usam.
 *
 * Por fila:
 *   size                jobs prontos para rodar agora (inclui os agendados que já venceram)
 *   delayed             jobs agendados para mais tarde
 *   reserved            jobs que um worker está processando
 *   oldest_age_seconds  há quantos segundos o job pronto mais velho espera (0 sem fila)
 */
interface reports_queue_stats
{
    /**
     * @return array<string, array{size: int, delayed: int, reserved: int, oldest_age_seconds: int}>
     */
    public function stats(): array;
}
