<?php

namespace MUCRM\engine\queue;

/**
 * Contrato da fila: banco (padrão) ou Redis.
 * O worker consome o mesmo formato de jobRow (id, payload, attempts, …).
 */
interface queue_driver
{
    public function push(job $job, int $delay = 0): bool;

    /**
     * Reserva o próximo job disponível (ou null).
     *
     * @return object{id: mixed, payload: string, attempts: int, signature: ?string, queue: string}|null
     */
    public function reserve(?string $queueName): ?object;

    public function delete(object $jobRow): void;

    /** Devolve o job à fila após falha recuperável. */
    public function release(object $jobRow, int $delaySeconds, string $error): void;

    /**
     * Move para falha definitiva (tabela ou lista Redis).
     *
     * @return bool false se a gravação falhar.
     */
    public function fail(object $jobRow, string $error): bool;
}
