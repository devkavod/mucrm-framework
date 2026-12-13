<?php

namespace MUCRM\engine\queue;

/**
 * Driver de fila que guarda os jobs que falharam de vez e sabe listá-los,
 * devolvê-los à fila e apagá-los. Os drivers database e redis implementam;
 * um driver próprio da aplicação só precisa implementar se quiser os comandos
 * jobs:failed, jobs:retry, jobs:forget e jobs:flush.
 *
 * Cada job falho é um objeto com: id, queue, payload, exception e failed_at
 * ('Y-m-d H:i:s' ou 'Y-m-d\TH:i:s').
 */
interface manages_failed_jobs
{
    /**
     * Jobs falhos, do mais recente para o mais antigo.
     *
     * @param int $limit Máximo de itens (0 = todos).
     * @return list<object>
     */
    public function failed_jobs(int $limit = 50): array;

    /** Um job falho pelo id, ou null. */
    public function find_failed(string $id): ?object;

    /**
     * Devolve o job falho à fila de origem (tentativas zeradas, disponível já)
     * e o tira da lista de falhas.
     *
     * @return bool false se o id não existir.
     */
    public function retry_failed(string $id): bool;

    /** Apaga um job falho. false se o id não existir. */
    public function forget_failed(string $id): bool;

    /**
     * Apaga os jobs falhos; com $before (timestamp), só os que falharam antes dele.
     *
     * @return int Quantos foram apagados.
     */
    public function flush_failed(?int $before = null): int;
}
