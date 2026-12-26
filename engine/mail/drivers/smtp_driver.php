<?php

namespace MUCRM\engine\mail\drivers;

use MUCRM\engine\mail\message;
use PHPMailer\PHPMailer\PHPMailer;

/**
 * Sends over SMTP (PHPMailer), using system.mail: host, port, username, password,
 * scheme (ssl, tls or empty). With no username, it connects without auth (an
 * internal server, MailHog/Mailpit in development).
 */
final class smtp_driver implements mail_driver
{
    /**
     * @param array<string, mixed> $config system.mail.
     */
    public function __construct(private readonly array $config)
    {
    }

    /** Connects to the SMTP server and sends the message. */
    public function send(message $message): void
    {
        $mailer = self::compose($message);

        $mailer->isSMTP();
        $mailer->Host     = (string) ($this->config['host'] ?? '');
        $mailer->Port     = (int) ($this->config['port'] ?? 587);
        $mailer->Timeout  = 15;
        $mailer->Username = (string) ($this->config['username'] ?? '');
        $mailer->Password = (string) ($this->config['password'] ?? '');
        $mailer->SMTPAuth = $mailer->Username !== '';

        $scheme = $this->config['scheme'] ?? '';

        if ($scheme === 'ssl') {
            $mailer->SMTPSecure  = PHPMailer::ENCRYPTION_SMTPS;
            $mailer->SMTPAutoTLS = false;
        } elseif ($scheme === 'tls') {
            $mailer->SMTPSecure  = PHPMailer::ENCRYPTION_STARTTLS;
            $mailer->SMTPAutoTLS = true;
        } else {
            $mailer->SMTPSecure  = '';
            $mailer->SMTPAutoTLS = true;
        }

        $mailer->send();
    }

    /**
     * PHPMailer with the message filled in, but not sent. http_driver uses it to get the email text
     * (MIME) for SES.
     */
    public static function compose(message $message): PHPMailer
    {
        if ($message->from === null) {
            throw new \RuntimeException('E-mail sem remetente: defina system.mail.from.address.');
        }

        $mailer = new PHPMailer(true);

        $mailer->CharSet = PHPMailer::CHARSET_UTF8;
        $mailer->setFrom($message->from['address'], $message->from['name']);

        foreach ($message->to as $address) {
            $mailer->addAddress($address['address'], $address['name']);
        }

        foreach ($message->cc as $address) {
            $mailer->addCC($address['address'], $address['name']);
        }

        foreach ($message->bcc as $address) {
            $mailer->addBCC($address['address'], $address['name']);
        }

        foreach ($message->replyTo as $address) {
            $mailer->addReplyTo($address['address'], $address['name']);
        }

        $mailer->isHTML(true);
        $mailer->Subject = $message->subject;
        $mailer->Body    = $message->html;
        $mailer->AltBody = $message->text;

        foreach ($message->attachments as $attachment) {
            $content = message::attachment_content($attachment);

            $mailer->addStringAttachment($content, $attachment['name'], PHPMailer::ENCODING_BASE64, message::attachment_mime($attachment, $content));
        }

        return $mailer;
    }
}
