<?php

namespace MUCRM\engine\mail;

use MUCRM\engine\mail\drivers\array_driver;
use MUCRM\engine\mail\drivers\http_driver;
use MUCRM\engine\mail\drivers\log_driver;
use MUCRM\engine\mail\drivers\mail_driver;
use MUCRM\engine\mail\drivers\smtp_driver;
use MUCRM\engine\queue\queue;
use MUCRM\engine\testing\mail_fake;

/**
 * Envio de e-mails. O transporte vem de system.mail.driver:
 *
 *   smtp  — servidor SMTP (padrão);
 *   log   — grava no log e não envia (desenvolvimento, homologação);
 *   array — guarda na memória (testes);
 *   http  — API do Postmark, Resend ou SES (system.mail.http).
 *
 *   mailer::send('cliente@empresa.com.br', new invoice_mail($invoice));
 *   mailer::send(['a@empresa.com' => 'Ana', 'b@empresa.com'], new report_mail());
 *   mailer::queue($customer->email, new invoice_mail($invoice));   // worker envia
 */
class mailer
{
    /** Driver trocado por código (testes); null = o do config. */
    private static ?mail_driver $driver = null;

    /** @var array<string, callable(array<string, mixed>): mail_driver> Drivers do app. */
    private static array $extensions = [];

    /**
     * Envia agora. Lança exceção se o transporte recusar.
     *
     * @param string|array<int|string, string> $to Destinatários (além dos de $mail->to()).
     */
    public static function send(string|array $to, mail $mail): bool
    {
        $message = $mail->build_message($to);

        if (mail_fake::active()) {
            return mail_fake::record_message($message, $mail);
        }

        return self::send_message($message);
    }

    /**
     * Monta o e-mail agora e entrega para a fila; o worker envia.
     * Vai para a fila só o dado (a mensagem pronta), não o objeto: anexos de arquivo
     * entram no payload, anexos do storage são lidos no envio.
     *
     * @param string|array<int|string, string> $to
     * @param int         $delay Segundos até o envio.
     * @param string|null $queue Nome da fila (padrão: system.mail.queue ou default).
     */
    public static function queue(string|array $to, mail $mail, int $delay = 0, ?string $queue = null): bool
    {
        $message = $mail->build_message($to);

        if (mail_fake::active()) {
            return mail_fake::record_message($message, $mail, true);
        }

        $job        = new send_mail_job(['message' => $message->with_embedded_files()->to_array()]);
        $job->queue = $queue ?? self::default_queue();

        return queue::push($job, $delay);
    }

    /**
     * Envia uma mensagem já montada pelo driver configurado.
     */
    public static function send_message(message $message): bool
    {
        self::driver()->send($message);

        return true;
    }

    /**
     * Driver em uso: o trocado por use_driver() ou o de system.mail.driver
     * (system.mail.mailer também é lido, para projetos antigos).
     */
    public static function driver(): mail_driver
    {
        if (self::$driver !== null) {
            return self::$driver;
        }

        $config = function_exists('config') ? (array) (config('system.mail') ?? []) : [];
        $name   = strtolower((string) (($config['driver'] ?? null) ?: ($config['mailer'] ?? null) ?: 'smtp'));

        if (isset(self::$extensions[$name])) {
            return (self::$extensions[$name])($config);
        }

        return match ($name) {
            'smtp'  => new smtp_driver($config),
            'log'   => new log_driver(),
            'array' => new array_driver(),
            'http'  => new http_driver((array) ($config['http'] ?? [])),
            default => throw new \InvalidArgumentException("system.mail.driver [{$name}] desconhecido: use smtp, log, array ou http."),
        };
    }

    /** Troca o driver por código (null volta ao do config). */
    public static function use_driver(?mail_driver $driver): void
    {
        self::$driver = $driver;
    }

    /**
     * Registra um driver do app, escolhido pelo nome em system.mail.driver.
     *
     * @param callable(array<string, mixed>): mail_driver $factory Recebe system.mail.
     */
    public static function extend(string $name, callable $factory): void
    {
        self::$extensions[strtolower($name)] = $factory;
    }

    /** Esquece driver trocado e drivers do app (para testes). */
    public static function flush(): void
    {
        self::$driver     = null;
        self::$extensions = [];
    }

    private static function default_queue(): string
    {
        $queue = function_exists('config') ? config('system.mail.queue') : null;

        return is_string($queue) && $queue !== '' ? $queue : 'default';
    }
}
