<?php

namespace MUCRM\engine\mail;

use MUCRM\engine\queue\job;
use MUCRM\engine\support\log;
use Throwable;

/**
 * Envia pela fila um e-mail de mailer::queue(). O payload é a mensagem já montada
 * (message::to_array), assinada como todo job: o worker não recria o objeto mail.
 */
final class send_mail_job extends job
{
    public int $tries = 3;

    /** @var list<int> Espera entre tentativas: servidor de e-mail fora costuma voltar em minutos. */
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
        // Sem o corpo do e-mail no log: só o suficiente para achar o envio.
        log::error('E-mail da fila não foi enviado: ' . $e->getMessage(), [
            'subject'    => $this->data['message']['subject'] ?? null,
            'recipients' => count($this->data['message']['to'] ?? []) + count($this->data['message']['cc'] ?? []) + count($this->data['message']['bcc'] ?? []),
        ]);
    }
}
