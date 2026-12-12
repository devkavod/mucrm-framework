<?php

namespace MUCRM\engine\queue;

use MUCRM\engine\support\log;
use Throwable;

/**
 * Base dos jobs da fila (tabela queue_jobs).
 *
 *   class send_report_job extends job
 *   {
 *       public function schedule(): ?string
 *       {
 *           return '@daily';          // opcional: agendado pelo cron:run
 *       }
 *
 *       public function handle(): void
 *       {
 *           $email = $this->data['email'];
 *           // ...
 *       }
 *   }
 *
 *   send_report_job::dispatch(['email' => 'admin@exemplo.com']);
 *
 * Os jobs são executados por php mucrm jobs:run e precisam estar em app/shared/jobs,
 * app/modules ou no namespace legado MUCRM\Jobs.
 *
 * Falhas: o worker respeita $tries e $backoff. Esgotadas as tentativas, move o job
 * para queue_failed_jobs e chama failed(). $timeout só é aplicado com a extensão
 * pcntl (Linux/macOS).
 */
abstract class job
{
    /**
     * Dados do job, gravados em JSON na fila.
     *
     * @var array<string, mixed>
     */
    protected array $data = [];

    /**
     * Máximo de tentativas, contando a primeira execução.
     */
    public int $tries = 3;

    /**
     * Espera, em segundos, antes de cada nova tentativa: o 1º item vale após a 1ª
     * falha, o 2º após a 2ª, e assim por diante; o último item vale para as demais.
     *
     * @var list<int>
     */
    public array $backoff = [10, 30, 120];

    /**
     * Tempo máximo de execução, em segundos (0 = sem limite). Aplicado só com a extensão
     * pcntl (Linux/macOS); sem ela, ignorado. Mantenha abaixo de 90 s: depois disso o
     * worker considera a reserva abandonada e outro worker pode pegar o mesmo job.
     */
    public int $timeout = 60;

    /**
     * Nome da fila, gravado na coluna queue.
     */
    public string $queue = 'default';

    /**
     * Não enfileira se já houver na fila um job com a mesma signature().
     */
    public bool $unique = false;

    /**
     * Com $unique, considera também os dados: jobs da mesma classe com dados
     * diferentes não são duplicados.
     */
    public bool $uniqueByPayload = false;

    /**
     * Próximos jobs da cadeia (só o worker preenche / consome).
     * Cada item: ['job' => FQCN, 'data' => array].
     *
     * @var list<array{job: class-string, data: array<string, mixed>}>|null
     */
    public ?array $chain = null;

    /**
     * ID do lote ao qual este job pertence (preenchido por queue::batch).
     */
    public ?string $batchId = null;

    /**
     * @param array<string, mixed> $data Dados do job.
     */
    public function __construct(array $data = [])
    {
        $this->data = $data;
    }

    /**
     * Expressão cron para o agendamento automático pelo cron:run (ex.: '0 3 * * *',
     * '@daily'); null = executa só quando despachado. Apenas jobs de app/shared/jobs,
     * de app/modules/{modulo}/jobs (e da pasta legada app/Jobs) são agendados.
     */
    public function schedule(): ?string
    {
        return null;
    }

    /**
     * Dados gravados na fila.
     *
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        return $this->data;
    }

    /**
     * Chave de duplicidade usada por $unique: a classe ou, com $uniqueByPayload,
     * o hash da classe com os dados.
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
     * Executa o job. Uma exceção faz o worker tentar novamente.
     */
    abstract public function handle(): void;

    /**
     * Chamado pelo worker quando o job falha definitivamente (após mover para
     * queue_failed_jobs); por padrão registra no log.
     */
    public function failed(Throwable $e): void
    {
        log::error(
            "Job falhou: " .
            static::class .
            " => " .
            $e->getMessage()
        );
    }

    /**
     * Cria o job com os dados e o coloca na fila.
     *
     * @param array<string, mixed> $data  Dados do job.
     * @param int                  $delay Segundos até o job ficar disponível.
     * @return bool false se o job for duplicado ($unique) ou a gravação falhar.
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
