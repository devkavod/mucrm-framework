<?php

namespace MUCRM\engine\queue;

use MUCRM\engine\cache\cache_manager;
use MUCRM\engine\cache\store;

/**
 * Progresso de um lote de jobs (quantos terminaram, quantos falharam, se fechou).
 * O estado vive no store de cache (file ou redis), não na tabela da fila.
 *
 *   $lote = queue::batch([$a, $b, $c])->name('import')->dispatch();
 *   batch::find($lote->id())->pending();
 */
final class batch
{
    private const TTL = 604800; // 7 dias

    private static ?store $store = null;

    /**
     * @param array{id: string, name: string, total: int, pending: int, finished: int, failed: int, created_at: int} $state
     */
    public function __construct(private array $state)
    {
    }

    public static function store(): store
    {
        return self::$store ??= cache_manager::store('queue_batch');
    }

    public static function set_store(?store $store): void
    {
        self::$store = $store;
    }

    public static function cache_key(string $id): string
    {
        return 'queue:batch:' . $id;
    }

    /**
     * Cria o registro do lote antes de enfileirar os jobs.
     */
    public static function create(string $id, string $name, int $total): self
    {
        $total = max(0, $total);

        $state = [
            'id'         => $id,
            'name'       => $name,
            'total'      => $total,
            'pending'    => $total,
            'finished'   => 0,
            'failed'     => 0,
            'created_at' => time(),
        ];

        self::store()->set_seconds(self::cache_key($id), $state, self::TTL);

        return new self($state);
    }

    public static function find(string $id): ?self
    {
        $raw = self::store()->get(self::cache_key($id));

        if (!is_array($raw) || !isset($raw['id'], $raw['total'])) {
            return null;
        }

        return new self([
            'id'         => (string) $raw['id'],
            'name'       => (string) ($raw['name'] ?? ''),
            'total'      => (int) $raw['total'],
            'pending'    => (int) ($raw['pending'] ?? 0),
            'finished'   => (int) ($raw['finished'] ?? 0),
            'failed'     => (int) ($raw['failed'] ?? 0),
            'created_at' => (int) ($raw['created_at'] ?? 0),
        ]);
    }

    /**
     * Job do lote terminou com sucesso.
     */
    public static function record_finished(string $id): void
    {
        self::mutate($id, static function (array &$state): void {
            $state['finished']++;
            $state['pending'] = max(0, (int) $state['pending'] - 1);
        });
    }

    /**
     * Job do lote falhou de forma definitiva (esgotou $tries).
     */
    public static function record_failed(string $id): void
    {
        self::mutate($id, static function (array &$state): void {
            $state['failed']++;
            $state['pending'] = max(0, (int) $state['pending'] - 1);
        });
    }

    /**
     * @param callable(array): void $callback
     */
    private static function mutate(string $id, callable $callback): void
    {
        $found = self::find($id);

        if ($found === null) {
            return;
        }

        $state = $found->state;
        $callback($state);
        self::store()->set_seconds(self::cache_key($id), $state, self::TTL);
    }

    public function id(): string
    {
        return $this->state['id'];
    }

    public function name(): string
    {
        return $this->state['name'];
    }

    public function total(): int
    {
        return $this->state['total'];
    }

    public function pending(): int
    {
        return $this->state['pending'];
    }

    public function finished(): int
    {
        return $this->state['finished'];
    }

    public function failed(): int
    {
        return $this->state['failed'];
    }

    /**
     * True quando nenhum job do lote ainda está pendente.
     */
    public function closed(): bool
    {
        return $this->state['pending'] === 0;
    }

    /**
     * Percentual 0–100 dos jobs que já saíram da pendência (sucesso ou falha).
     */
    public function progress(): float
    {
        $total = $this->state['total'];

        if ($total <= 0) {
            return 100.0;
        }

        $done = $this->state['finished'] + $this->state['failed'];

        return round(($done / $total) * 100, 2);
    }

    /**
     * Relê o store (útil depois que o worker avançou o lote).
     */
    public function refresh(): self
    {
        $fresh = self::find($this->id());

        if ($fresh !== null) {
            $this->state = $fresh->state;
        }

        return $this;
    }
}
