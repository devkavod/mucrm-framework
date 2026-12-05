<?php

namespace MUCRM\engine\queue;

use MUCRM\engine\support\log;
use Throwable;

abstract class job
{
    /**
     * Dados serializáveis do job
     */
    protected array $data = [];

    /**
     * Máximo de tentativas
     */
    public int $tries = 3;

    /**
     * Delay entre retries
     */
    public array $backoff = [10, 30, 120];

    /**
     * Timeout máximo
     */
    public int $timeout = 60;

    /**
     * Nome da fila
     */
    public string $queue = 'default';

    /**
     * Impede jobs duplicados
     */
    public bool $unique = false;

    /**
     * Unique baseado no payload
     */
    public bool $uniqueByPayload = false;

    public function __construct(array $data = [])
    {
        $this->data = $data;
    }

    /**
     * Scheduler automático
     */
    public function schedule(): ?string
    {
        return null;
    }

    /**
     * Payload serializável
     */
    public function payload(): array
    {
        return $this->data;
    }

    /**
     * Gera assinatura única do job
     */
    public function signature(): string
    {
        if ($this->uniqueByPayload) {

            return md5(
                static::class .
                serialize($this->payload())
            );
        }

        return static::class;
    }

    /**
     * Execução do job
     */
    abstract public function handle(): void;

    /**
     * Hook quando falhar definitivamente
     */
    public function failed(Throwable $e): void
    {
        log::error(
            "job failed: " .
            static::class .
            " => " .
            $e->getMessage()
        );
    }

    /**
     * dispatch rápido
     */
    public static function dispatch(
        array $data = [],
        int $delay = 0
    ): bool {

        return queue::push(
            new static($data),
            $delay
        );
    }
}
