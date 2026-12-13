<?php

namespace MUCRM\engine\queue;

use InvalidArgumentException;
use RuntimeException;

/**
 * Jobs que falharam de vez (esgotaram $tries): listar, reprocessar e apagar.
 * É o que os comandos jobs:failed, jobs:retry, jobs:forget e jobs:flush usam,
 * e o que um painel administrativo deve chamar.
 *
 *   failed_jobs::all();                 // [['id' => '12', 'job' => 'MUCRM\shared\jobs\send_invoice', 'error' => '...', ...]]
 *   failed_jobs::retry('12');           // volta para a fila de origem
 *   failed_jobs::retry_all();           // todos
 *   failed_jobs::forget('12');          // apaga um
 *   failed_jobs::flush('7d');           // apaga os que falharam há mais de 7 dias
 *
 * Funciona com o driver da fila configurado (database ou redis).
 */
final class failed_jobs
{
    /**
     * Lista os jobs falhos, do mais recente para o mais antigo.
     *
     * @param int $limit Máximo de itens (0 = todos).
     * @return list<array{id: string, queue: string, job: string, error: string, exception: string, failed_at: string, payload: string}>
     */
    public static function all(int $limit = 50): array
    {
        return array_map(
            static fn (object $row): array => self::describe($row),
            self::store()->failed_jobs(max(0, $limit))
        );
    }

    /**
     * Um job falho pelo id, no mesmo formato de all(), ou null.
     *
     * @return array{id: string, queue: string, job: string, error: string, exception: string, failed_at: string, payload: string}|null
     */
    public static function find(string|int $id): ?array
    {
        $row = self::store()->find_failed((string) $id);

        return $row !== null ? self::describe($row) : null;
    }

    /** Quantos jobs falhos existem. */
    public static function count(): int
    {
        return count(self::store()->failed_jobs(0));
    }

    /** Devolve o job à fila de origem. false se o id não existir. */
    public static function retry(string|int $id): bool
    {
        return self::store()->retry_failed((string) $id);
    }

    /**
     * Devolve todos os jobs falhos à fila.
     *
     * @return int Quantos voltaram.
     */
    public static function retry_all(): int
    {
        $store = self::store();
        $count = 0;

        foreach ($store->failed_jobs(0) as $row) {
            if ($store->retry_failed((string) $row->id)) {
                $count++;
            }
        }

        return $count;
    }

    /** Apaga um job falho. false se o id não existir. */
    public static function forget(string|int $id): bool
    {
        return self::store()->forget_failed((string) $id);
    }

    /**
     * Apaga os jobs falhos. Com $older ('7d', '12h', '30m', '45s' ou segundos),
     * só os que falharam há mais tempo que isso.
     *
     * @return int Quantos foram apagados.
     */
    public static function flush(string|int|null $older = null): int
    {
        $before = $older === null || $older === '' ? null : time() - self::seconds($older);

        return self::store()->flush_failed($before);
    }

    /**
     * Converte '7d', '12h', '30m', '45s' ou um número (segundos) em segundos.
     *
     * @throws InvalidArgumentException Formato desconhecido.
     */
    public static function seconds(string|int $duration): int
    {
        if (is_int($duration)) {
            return max(0, $duration);
        }

        if (!preg_match('/^\s*(\d+)\s*([smhd]?)\s*$/i', $duration, $m)) {
            throw new InvalidArgumentException("Duração inválida: {$duration} (use 7d, 12h, 30m ou 45s).");
        }

        $unit = [
            ''  => 1,
            's' => 1,
            'm' => 60,
            'h' => 3600,
            'd' => 86400,
        ][strtolower($m[2])];

        return (int) $m[1] * $unit;
    }

    /**
     * O driver da fila, se ele guardar jobs falhos.
     */
    private static function store(): manages_failed_jobs
    {
        $driver = queue::driver();

        if (!$driver instanceof manages_failed_jobs) {
            throw new RuntimeException(
                'O driver de fila ' . get_class($driver) . ' não implementa ' . manages_failed_jobs::class . '.'
            );
        }

        return $driver;
    }

    /**
     * Linha crua do driver → formato de leitura: classe do job e a primeira linha do erro.
     *
     * @return array{id: string, queue: string, job: string, error: string, exception: string, failed_at: string, payload: string}
     */
    private static function describe(object $row): array
    {
        $payload   = (string) ($row->payload ?? '');
        $decoded   = json_decode($payload, true);
        $exception = (string) ($row->exception ?? '');

        // (string) $exception começa com "RuntimeException: mensagem in arquivo:linha".
        $firstLine = trim((string) strtok($exception, "\n"));

        if (mb_strlen($firstLine) > 300) {
            $firstLine = mb_substr($firstLine, 0, 297) . '...';
        }

        return [
            'id'        => (string) ($row->id ?? ''),
            'queue'     => (string) ($row->queue ?? 'default'),
            'job'       => is_array($decoded) && is_string($decoded['job'] ?? null) ? $decoded['job'] : '?',
            'error'     => $firstLine,
            'exception' => $exception,
            'failed_at' => str_replace('T', ' ', substr((string) ($row->failed_at ?? ''), 0, 19)),
            'payload'   => $payload,
        ];
    }
}
