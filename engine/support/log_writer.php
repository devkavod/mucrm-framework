<?php

namespace MUCRM\engine\support;

/**
 * Class log_writer
 *
 * Writer de log isolado por canal. Grava em storage/logs/{channel}.log.
 *
 * @package App\mucrm\engine\support
 */
class log_writer
{
    /** @var string */
    private string $channel;

    public function __construct(string $channel)
    {
        $this->channel = $channel;
    }

    /**
     * Caminho absoluto do arquivo deste canal.
     */
    private function path(): string
    {
        // Raiz do projeto consumidor (não a pasta do engine, que pode estar em vendor/).
        $root = \MUCRM\engine\core\kernel::base_path();
        $dir  = $root !== '' ? $root . '/storage/logs' : __DIR__ . '/../../../storage/logs';

        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        return $dir . '/' . $this->channel . '.log';
    }

    /**
     * Escreve uma entrada no arquivo do canal.
     * Formato: [2026-05-01T11:20:01] ERROR: Mensagem aqui {"contexto": "dados"}
     *
     * @param string $level
     * @param string $message
     * @param array  $context
     * @return void
     */
    public function write(string $level, string $message, array $context = []): void
    {
        $date        = date('Y-m-d\TH:i:s');
        $level       = strtoupper($level);
        $contextJson = !empty($context) ? json_encode($context, JSON_UNESCAPED_UNICODE) : '';

        $logEntry = sprintf("[%s] %s: %s %s" . PHP_EOL, $date, $level, $message, $contextJson);

        file_put_contents($this->path(), $logEntry, FILE_APPEND | LOCK_EX);
    }

    public function info(string $message, array $context = []): void
    {
        $this->write('info', $message, $context);
    }

    public function error(string $message, array $context = []): void
    {
        $this->write('error', $message, $context);
    }

    public function warning(string $message, array $context = []): void
    {
        $this->write('warning', $message, $context);
    }
}
