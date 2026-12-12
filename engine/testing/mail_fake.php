<?php

namespace MUCRM\engine\testing;

use MUCRM\engine\mail\mail;

/**
 * Dublê do mailer: grava o envio e não fala com SMTP.
 *
 *   mail_fake::fake();
 *   mailer::send('a@b.com', new welcome_mail('Ana'));
 *   mail_fake::assert_sent_to('a@b.com');
 *   mail_fake::clear();
 */
final class mail_fake
{
    private static bool $active = false;

    /** @var list<array{to: string, subject: string, mail: mail}> */
    private static array $sent = [];

    public static function fake(): void
    {
        self::$active = true;
        self::$sent   = [];
    }

    public static function active(): bool
    {
        return self::$active;
    }

    public static function clear(): void
    {
        self::$active = false;
        self::$sent   = [];
    }

    public static function record(string $to, mail $mail): bool
    {
        self::$sent[] = [
            'to'      => $to,
            'subject' => $mail->subject(),
            'mail'    => $mail,
        ];

        return true;
    }

    /**
     * @return list<array{to: string, subject: string, mail: mail}>
     */
    public static function sent(): array
    {
        return self::$sent;
    }

    public static function assert_sent_to(string $to): void
    {
        foreach (self::$sent as $entry) {
            if ($entry['to'] === $to) {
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
