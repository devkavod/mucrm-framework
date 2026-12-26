<?php

namespace MUCRM\engine\mail;

use MUCRM\engine\queue\job;
use MUCRM\engine\support\log;
use Throwable;

/**
 * Sends an email that mailer::queue() put on the queue. The job data is the finished message
 * (message::to_array), signed like in every job; the mail object is not built again.
 */
final class send_mail_job extends job
{
    public int $tries = 3;

    /** @var list<int> Wait between tries: a mail server that's down usually comes back in minutes. */
    public array $backoff = [30, 120, 600];

    /** Sends the message. */
    public function handle(): void
    {
        $data = $this->data['message'] ?? null;

        if (!is_array($data)) {
            throw new \RuntimeException('send_mail_job sem a mensagem no payload.');
        }

        mailer::send_message(message::from_array($data));
    }

    /** Runs when all the attempts failed: writes the error to the log. */
    public function failed(Throwable $e): void
    {
        // The email text does not go to the log, only what is needed to find the email.
        log::error('E-mail da fila não foi enviado: ' . $e->getMessage(), [
            'subject'    => $this->data['message']['subject'] ?? null,
            'recipients' => count($this->data['message']['to'] ?? []) + count($this->data['message']['cc'] ?? []) + count($this->data['message']['bcc'] ?? []),
        ]);
    }
}
