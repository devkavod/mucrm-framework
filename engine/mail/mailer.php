<?php

namespace MUCRM\engine\mail;

use PHPMailer\PHPMailer\PHPMailer;

/**
 * Envio de e-mails por SMTP (PHPMailer), configurado em system.mail:
 * host, port, username, password, scheme (ssl, tls ou vazio) e from.address/from.name.
 */
class mailer
{
    /**
     * Envia o e-mail em HTML.
     *
     * @param string $to   Destinatário.
     * @param mail   $mail E-mail a enviar.
     * @throws \PHPMailer\PHPMailer\Exception Se o envio falhar.
     */
    public static function send(
        string $to,
        mail $mail
    ): bool {

        if (\MUCRM\engine\testing\mail_fake::active()) {
            return \MUCRM\engine\testing\mail_fake::record($to, $mail);
        }

        $phpMailer = new PHPMailer(true);

        $phpMailer->isSMTP();

        $phpMailer->Host = config('system.mail.host');
        $phpMailer->Port = (int) config('system.mail.port');

        $phpMailer->SMTPAuth = true;
        $phpMailer->Username = config('system.mail.username');
        $phpMailer->Password = config('system.mail.password');

        $scheme = config('system.mail.scheme');

        if ($scheme === 'ssl') {
            $phpMailer->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
            $phpMailer->SMTPAutoTLS = false;
        } elseif ($scheme === 'tls') {
            $phpMailer->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
            $phpMailer->SMTPAutoTLS = true;
        } else {
            $phpMailer->SMTPSecure = '';
            $phpMailer->SMTPAutoTLS = true;
        }

        $phpMailer->Timeout = 15;

        $phpMailer->setFrom(
            config('system.mail.from.address'),
            config('system.mail.from.name')
        );

        $phpMailer->addAddress($to);

        $phpMailer->CharSet = 'UTF-8';
        $phpMailer->isHTML(true);

        $phpMailer->Subject = $mail->subject();
        $phpMailer->Body = $mail->render();

        return $phpMailer->send();
    }
}
