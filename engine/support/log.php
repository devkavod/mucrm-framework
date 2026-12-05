<?php

namespace MUCRM\engine\support;

/**
 * Class Log
 *
 * Sistema de registro de logs do framework MUCRM.
 * Suporta canais isolados (ex: admin, support) gravando em arquivos separados
 * sob storage/logs/{channel}.log — o canal default permanece mucrm.log.
 *
 * @package App\mucrm\engine\support
 */
class log
{
    /** Canal padrão do framework. */
    public const DEFAULT_CHANNEL = 'mucrm';

    /** @var string Canal ativo para chamadas estáticas diretas. */
    private static string $defaultChannel = self::DEFAULT_CHANNEL;

    /** @var array<string, log_writer> */
    private static array $writers = [];

    /**
     * Retorna um writer fluente para o canal informado.
     *
     * Uso: log::channel('admin')->info('Painel acessado');
     *
     * @param string $channel
     * @return log_writer
     */
    public static function channel(string $channel): log_writer
    {
        $channel = self::sanitize_channel($channel);

        if (!isset(self::$writers[$channel])) {
            self::$writers[$channel] = new log_writer($channel);
        }

        return self::$writers[$channel];
    }

    /**
     * Sanitiza o nome do canal para uso em filesystem.
     */
    private static function sanitize_channel(string $channel): string
    {
        $channel = strtolower(trim($channel));
        $channel = preg_replace('/[^a-z0-9_\-]/', '_', $channel) ?: self::DEFAULT_CHANNEL;

        return $channel === '' ? self::DEFAULT_CHANNEL : $channel;
    }

    /**
     * Escreve uma entrada no arquivo de log do canal default.
     *
     * @param string $level Nível do log (info, error, warning).
     * @param string $message Mensagem descritiva do evento.
     * @param array $context Dados adicionais para debug (opcional).
     * @return void
     */
    public static function write(string $level, string $message, array $context = []): void
    {
        self::channel(self::$defaultChannel)->write($level, $message, $context);
    }

    /**
     * Registra uma mensagem informativa.
     *
     * @param string $message Mensagem do log.
     * @param array $context Dados adicionais (opcional).
     * @return void
     */
    public static function info(string $message, array $context = []): void
    {
        self::write('info', $message, $context);
    }

    /**
     * Registra um erro crítico.
     *
     * @param string $message Mensagem do erro.
     * @param array $context Dados adicionais (opcional).
     * @return void
     */
    public static function error(string $message, array $context = []): void
    {
        self::write('error', $message, $context);
    }

    /**
     * Registra um aviso (situação inesperada mas não fatal).
     *
     * @param string $message Mensagem do aviso.
     * @param array $context Dados adicionais (opcional).
     * @return void
     */
    public static function warning(string $message, array $context = []): void
    {
        self::write('warning', $message, $context);
    }
}
