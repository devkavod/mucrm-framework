<?php

namespace MUCRM\engine\mail\drivers;

use MUCRM\engine\mail\message;
use MUCRM\engine\support\log;

/**
 * Não envia: grava o e-mail no log (destinatários, assunto, anexos e o texto).
 * Para desenvolvimento e homologação, onde ninguém de fora pode receber.
 */
final class log_driver implements mail_driver
{
    public function send(message $message): void
    {
        $attachments = [];

        foreach ($message->attachments as $attachment) {
            $content       = message::attachment_content($attachment);
            $attachments[] = [
                'name'  => $attachment['name'],
                'mime'  => message::attachment_mime($attachment, $content),
                'bytes' => strlen($content),
            ];
        }

        $list = static fn (array $addresses): array => array_map(static fn (array $a) => $a['address'], $addresses);

        log::info('E-mail não enviado (system.mail.driver = log): ' . $message->subject, [
            'from'        => $message->from['address'] ?? null,
            'to'          => $list($message->to),
            'cc'          => $list($message->cc),
            'bcc'         => $list($message->bcc),
            'reply_to'    => $list($message->replyTo),
            'subject'     => $message->subject,
            'attachments' => $attachments,
            'text'        => $message->text,
        ]);
    }
}
