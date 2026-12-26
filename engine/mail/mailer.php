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
 * Sends email. How it is sent comes from system.mail.driver:
 *
 *   smtp  — SMTP server (default);
 *   log   — writes to the log and does not send (development, staging);
 *   array — keeps messages in memory (tests);
 *   http  — Postmark, Resend or SES API (system.mail.http).
 *
 *   mailer::send('cliente@empresa.com.br', new invoice_mail($invoice));
 *   mailer::send(['a@empresa.com' => 'Ana', 'b@empresa.com'], new report_mail());
 *   mailer::queue($customer->email, new invoice_mail($invoice));   // the worker sends it
 */
class mailer
{
    /** Driver swapped in code (tests); null = the one from config. */
    private static ?mail_driver $driver = null;

    /** @var array<string, callable(array<string, mixed>): mail_driver> App drivers. */
    private static array $extensions = [];

    /**
     * Sends now. Throws if the transport refuses.
     *
     * @param string|array<int|string, string> $to Recipients (in addition to $mail->to()).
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
     * Builds the email now and puts it on the queue; the worker sends it later. Only the finished
     * message goes on the queue, not the object. Files from the server are copied into it; files
     * from storage are read when the email is sent.
     *
     * @param string|array<int|string, string> $to
     * @param int         $delay Seconds until the send.
     * @param string|null $queue Queue name (default: system.mail.queue or default).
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
     * Sends an already-built message through the configured driver.
     */
    public static function send_message(message $message): bool
    {
        self::driver()->send($message);

        return true;
    }

    /**
     * Driver in use: the one set by use_driver(), or the one in system.mail.driver
     * (system.mail.mailer is also accepted).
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

    /** Swaps the driver in code (null goes back to the one from config). */
    public static function use_driver(?mail_driver $driver): void
    {
        self::$driver = $driver;
    }

    /**
     * Registers an app driver, chosen by name in system.mail.driver.
     *
     * @param callable(array<string, mixed>): mail_driver $factory Receives system.mail.
     */
    public static function extend(string $name, callable $factory): void
    {
        self::$extensions[strtolower($name)] = $factory;
    }

    /** Tests: forgets the driver set by use_driver() and the app's drivers. */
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
