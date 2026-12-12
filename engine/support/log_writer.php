<?php

namespace MUCRM\engine\support;

/**
 * Writer de log isolado por canal. Grava em storage/logs/{channel}.log.
 */
class log_writer
{
    private string $channel;

    /** @param string $channel Nome do canal (arquivo storage/logs/{canal}.log). */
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
            mkdir($dir, 0775, true);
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
     */
    public function write(string $level, string $message, array $context = []): void
    {
        $context = request_context::merge_into($context);

        $date        = date('Y-m-d\TH:i:s');
        $level       = strtoupper($level);
        $contextJson = $context !== [] ? json_encode($context, JSON_UNESCAPED_UNICODE) : '';

        $logEntry = sprintf("[%s] %s: %s %s" . PHP_EOL, $date, $level, $message, $contextJson);

        file_put_contents($this->path(), $logEntry, FILE_APPEND | LOCK_EX);
    }

    /** Registra uma mensagem INFO. */
    public function info(string $message, array $context = []): void
    {
        $this->write('info', $message, $context);
    }

    /** Registra uma mensagem ERROR. */
    public function error(string $message, array $context = []): void
    {
        $this->write('error', $message, $context);
    }

    /** Registra uma mensagem WARNING. */
    public function warning(string $message, array $context = []): void
    {
        $this->write('warning', $message, $context);
    }
}
