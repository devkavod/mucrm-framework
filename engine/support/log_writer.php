<?php

namespace MUCRM\engine\support;

use DateTimeImmutable;

/**
 * Writer de log de um canal. O destino e o formato vêm de system.log (ver log).
 *
 *   driver file    storage/logs/{canal}.log
 *   driver daily   storage/logs/{canal}-AAAA-MM-DD.log, apagando os mais antigos que 'days'
 *   driver stderr  saída de erro do processo
 *
 *   formato line   [2026-12-13T10:00:00] ERROR: mensagem {"request_id":"..."}
 *   formato json   {"timestamp":"...","level":"error","channel":"mucrm","message":"...","request_id":"...","context":{...}}
 */
class log_writer
{
    private string $channel;

    /**
     * Dia em que a limpeza do daily já rodou neste processo, por pasta e canal.
     *
     * @var array<string, string>
     */
    private static array $prunedOn = [];

    /** @param string $channel Nome do canal (arquivo storage/logs/{canal}.log). */
    public function __construct(string $channel)
    {
        $this->channel = $channel;
    }

    /**
     * Escreve uma entrada no canal, se o nível alcançar o mínimo configurado.
     *
     * @param string $level   Nível do PSR-3 (debug ... emergency).
     * @param string $message Mensagem.
     * @param array  $context Dados adicionais; as chaves sensíveis viram ***.
     */
    public function write(string $level, string $message, array $context = []): void
    {
        $settings = log::settings();
        $level    = strtolower($level);

        if (log::priority($level) < log::priority($settings['level'])) {
            return;
        }

        // request_id, trace_id e user_id entram sem sobrescrever o que veio na mão.
        $context = log::redact(log::normalize($context + log::ambient()), $settings['redact']);

        $line = $settings['format'] === 'json'
            ? $this->json_line($level, $message, $context)
            : $this->text_line($level, $message, $context, $settings['driver'] === 'stderr');

        if ($settings['driver'] === 'stderr') {
            log::write_stderr($line);

            return;
        }

        if ($settings['driver'] === 'daily') {
            $this->append($this->daily_path(), $line);
            $this->prune_daily($settings['days']);

            return;
        }

        $this->append($this->path(), $line);
    }

    public function debug(string $message, array $context = []): void
    {
        $this->write('debug', $message, $context);
    }

    public function info(string $message, array $context = []): void
    {
        $this->write('info', $message, $context);
    }

    public function notice(string $message, array $context = []): void
    {
        $this->write('notice', $message, $context);
    }

    public function warning(string $message, array $context = []): void
    {
        $this->write('warning', $message, $context);
    }

    public function error(string $message, array $context = []): void
    {
        $this->write('error', $message, $context);
    }

    public function critical(string $message, array $context = []): void
    {
        $this->write('critical', $message, $context);
    }

    public function alert(string $message, array $context = []): void
    {
        $this->write('alert', $message, $context);
    }

    public function emergency(string $message, array $context = []): void
    {
        $this->write('emergency', $message, $context);
    }

    // ─── Formatos ────────────────────────────────────────────────────────────

    /**
     * [2026-12-13T10:00:00] ERROR: mensagem {"contexto":1}
     * No stderr vários canais dividem a mesma saída: o nome do canal vai junto (mucrm.ERROR).
     */
    private function text_line(string $level, string $message, array $context, bool $withChannel): string
    {
        $label       = ($withChannel ? $this->channel . '.' : '') . strtoupper($level);
        $contextJson = $context !== [] ? self::json($context) : '';

        return sprintf('[%s] %s: %s %s', date('Y-m-d\TH:i:s'), $label, $message, $contextJson) . PHP_EOL;
    }

    /**
     * Um objeto JSON por linha. request_id, trace_id e user_id ficam no topo, para o
     * coletor indexar sem abrir o contexto.
     */
    private function json_line(string $level, string $message, array $context): string
    {
        $record = [
            'timestamp' => (new DateTimeImmutable())->format('Y-m-d\TH:i:s.vP'),
            'level'     => $level,
            'channel'   => $this->channel,
            'message'   => $message,
        ];

        foreach (['request_id', 'trace_id', 'user_id'] as $key) {
            if (array_key_exists($key, $context)) {
                $record[$key] = $context[$key];
                unset($context[$key]);
            }
        }

        if ($context !== []) {
            $record['context'] = $context;
        }

        return self::json($record) . PHP_EOL;
    }

    private static function json(array $data): string
    {
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR;

        return (string) json_encode($data, $flags);
    }

    // ─── Arquivos ────────────────────────────────────────────────────────────

    /**
     * Pasta storage/logs do projeto (criada se faltar).
     */
    private function directory(): string
    {
        // Raiz do projeto consumidor (não a pasta do engine, que pode estar em vendor/).
        $root = \MUCRM\engine\core\kernel::base_path();
        $dir  = $root !== '' ? $root . '/storage/logs' : __DIR__ . '/../../../storage/logs';

        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        return $dir;
    }

    /**
     * Caminho do arquivo do driver file.
     */
    private function path(): string
    {
        return $this->directory() . '/' . $this->channel . '.log';
    }

    /**
     * Caminho do arquivo do dia no driver daily.
     */
    private function daily_path(): string
    {
        return $this->directory() . '/' . $this->channel . '-' . date('Y-m-d') . '.log';
    }

    private function append(string $path, string $line): void
    {
        file_put_contents($path, $line, FILE_APPEND | LOCK_EX);
    }

    /**
     * Apaga os arquivos do canal com data anterior à retenção: com 14 dias, ficam o de
     * hoje e os 13 anteriores. Roda uma vez por dia em cada processo.
     */
    private function prune_daily(int $days): void
    {
        if ($days <= 0) {
            return;
        }

        $dir   = $this->directory();
        $key   = $dir . '|' . $this->channel;
        $today = date('Y-m-d');

        if ((self::$prunedOn[$key] ?? null) === $today) {
            return;
        }

        self::$prunedOn[$key] = $today;

        $oldestKept = date('Y-m-d', strtotime($today . ' -' . ($days - 1) . ' days'));
        $pattern    = '/^' . preg_quote($this->channel, '/') . '-(\d{4}-\d{2}-\d{2})\.log$/';

        foreach (scandir($dir) ?: [] as $file) {
            if (preg_match($pattern, $file, $m) && $m[1] < $oldestKept) {
                @unlink($dir . '/' . $file);
            }
        }
    }

    /**
     * Testes: esquece em que dia a limpeza do daily rodou.
     */
    public static function forget_pruning(): void
    {
        self::$prunedOn = [];
    }
}
