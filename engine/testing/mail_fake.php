<?php

namespace MUCRM\engine\testing;

use MUCRM\engine\mail\mail;
use MUCRM\engine\mail\message;

/**
 * Stand-in for the mailer: records the send and does not talk to SMTP or the queue.
 *
 *   mail_fake::fake();
 *   mailer::send('a@b.com', new welcome_mail('Ana'));
 *   mail_fake::assert_sent_to('a@b.com');
 *
 *   mailer::queue('a@b.com', new invoice_mail($invoice));
 *   mail_fake::assert_queued_to('a@b.com');
 *   mail_fake::queued()[0]['message']->attachments;   // the built message
 *
 *   mail_fake::clear();
 *
 * sent() only has what was sent now; queued() has what would have gone on the queue.
 */
final class mail_fake
{
    private static bool $active = false;

    /** @var list<array{to: string, subject: string, mail: mail, message: ?message}> */
    private static array $sent = [];

    /** @var list<array{to: string, subject: string, mail: mail, message: message}> */
    private static array $queued = [];

    public static function fake(): void
    {
        self::$active = true;
        self::$sent   = [];
        self::$queued = [];
    }

    public static function active(): bool
    {
        return self::$active;
    }

    public static function clear(): void
    {
        self::$active = false;
        self::$sent   = [];
        self::$queued = [];
    }

    public static function record(string $to, mail $mail): bool
    {
        self::$sent[] = [
            'to'      => $to,
            'subject' => $mail->subject(),
            'mail'    => $mail,
            'message' => null,
        ];

        return true;
    }

    /**
     * Grava a mensagem montada pelo mailer (send ou queue).
     */
    public static function record_message(message $message, mail $mail, bool $queued = false): bool
    {
        $first = $message->to[0] ?? $message->cc[0] ?? $message->bcc[0] ?? ['address' => ''];

        $entry = [
            'to'      => $first['address'],
            'subject' => $message->subject,
            'mail'    => $mail,
            'message' => $message,
        ];

        if ($queued) {
            self::$queued[] = $entry;
        } else {
            self::$sent[] = $entry;
        }

        return true;
    }

    /**
     * @return list<array{to: string, subject: string, mail: mail, message: ?message}>
     */
    public static function sent(): array
    {
        return self::$sent;
    }

    /**
     * @return list<array{to: string, subject: string, mail: mail, message: message}>
     */
    public static function queued(): array
    {
        return self::$queued;
    }

    /** Any queued email for this address (in to, cc or bcc)? */
    public static function assert_queued_to(string $to): void
    {
        foreach (self::$queued as $entry) {
            if (in_array(strtolower($to), $entry['message']->recipients(), true)) {
                return;
            }
        }

        throw new \RuntimeException("Nenhum e-mail na fila para {$to}.");
    }

    public static function assert_queued_count(int $count): void
    {
        $actual = count(self::$queued);

        if ($actual !== $count) {
            throw new \RuntimeException("Esperava {$count} e-mail(s) na fila, gravou {$actual}.");
        }
    }

    /** Any sent email for this address (in to, cc or bcc)? */
    public static function assert_sent_to(string $to): void
    {
        foreach (self::$sent as $entry) {
            if ($entry['to'] === $to || ($entry['message'] !== null && in_array(strtolower($to), $entry['message']->recipients(), true))) {
                return;
            }
        }

        throw new \RuntimeException("Nenhum e-mail gravado para {$to}.");
    }

    /**
     * @param callable(string, mail): bool $callback
     */
    public static function assert_sent(callable $callback): void
    {
        foreach (self::$sent as $entry) {
            if ($callback($entry['to'], $entry['mail'])) {
                return;
            }
        }

        throw new \RuntimeException('Nenhum e-mail gravado bate com a asserção.');
    }

    public static function assert_sent_count(int $count): void
    {
        $actual = count(self::$sent);

        if ($actual !== $count) {
            throw new \RuntimeException("Esperava {$count} e-mail(s), gravou {$actual}.");
        }
    }

    public static function assert_nothing_sent(): void
    {
        self::assert_sent_count(0);
    }
}
