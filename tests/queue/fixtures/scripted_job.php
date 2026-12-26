<?php

/**
 * Job cujo handle() é uma função escrita no próprio teste. Fica em MUCRM\shared\jobs
 * porque o worker só executa jobs da aplicação.
 */

namespace MUCRM\shared\jobs\worker_fixture;

use MUCRM\engine\queue\job;
use Throwable;

class scripted_job extends job
{
    public int $tries = 1;

    /** @var list<int> */
    public array $backoff = [0];

    /** @var array<string, callable(scripted_job): void> nome => o que o handle() faz */
    public static array $scripts = [];

    /** @var list<string> Nome de cada job executado, em ordem. */
    public static array $ran = [];

    /** @var list<string> Mensagens recebidas em failed(). */
    public static array $failures = [];

    public static function reset(): void
    {
        self::$scripts  = [];
        self::$ran      = [];
        self::$failures = [];
    }

    /** @param (callable(scripted_job): void)|null $script */
    public static function make(string $name, ?callable $script = null): self
    {
        if ($script !== null) {
            self::$scripts[$name] = $script;
        }

        return new self(['name' => $name]);
    }

    public function handle(): void
    {
        $name        = (string) $this->data['name'];
        self::$ran[] = $name;

        if (isset(self::$scripts[$name])) {
            (self::$scripts[$name])($this);
        }
    }

    public function failed(Throwable $e): void
    {
        self::$failures[] = $e->getMessage();
    }
}
