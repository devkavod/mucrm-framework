<?php

namespace MUCRM\engine\mail;

use MUCRM\engine\queue\job;
use MUCRM\engine\support\log;
use Throwable;

/**
 * Sends a mailer::queue() email through the queue. The payload is the message
 * already built (message::to_array), signed like every job: the worker does not
 * rebuild the mail object.
 */
final class send_mail_job extends job
{
    public int $tries = 3;

    /** @var list<int> Wait between tries: a mail server that's down usually comes back in minutes. */
    public array $backoff = [30, 120, 600];

    public function handle(): void
    {
        $data = $this->data['message'] ?? null;

        if (!is_array($data)) {
            throw new \RuntimeException('send_mail_job sem a mensagem no payload.');
        }

        mailer::send_message(message::from_array($data));
    }

    public function failed(Throwable $e): void
    {
        // Leave the body out of the log: just enough to find the send.
        log::error('E-mail da fila não foi enviado: ' . $e->getMessage(), [
            'subject'    => $this->data['message']['subject'] ?? null,
            'recipients' => count($this->data['message']['to'] ?? []) + count($this->data['message']['cc'] ?? []) + count($this->data['message']['bcc'] ?? []),
        ]);
    }
}
