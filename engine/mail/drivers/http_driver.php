<?php

namespace MUCRM\engine\mail\drivers;

use MUCRM\engine\http\http;
use MUCRM\engine\http\response;
use MUCRM\engine\mail\message;
use MUCRM\engine\support\aws_signature;

/**
 * Sends through the HTTP API of an email service, with no extra package. system.mail.http:
 *
 *   'provider' => 'postmark',   // postmark, resend or ses
 *   'token'    => '...',        // postmark and resend
 *   'key', 'secret', 'region'   // ses (SES region, e.g. sa-east-1)
 *   'endpoint' => null,         // another API address (proxy, test environment)
 *   'message_stream' => null,   // postmark: which stream to use (default: outbound)
 *
 * Attachments go inside the message as base64 (text that represents the bytes of the file).
 */
final class http_driver implements mail_driver
{
    /**
     * @param array<string, mixed> $config system.mail.http.
     */
    public function __construct(private readonly array $config)
    {
    }

    /** Sends the message through the service in 'provider'. */
    public function send(message $message): void
    {
        if ($message->from === null) {
            throw new \RuntimeException('E-mail sem remetente: defina system.mail.from.address.');
        }

        match (strtolower((string) ($this->config['provider'] ?? ''))) {
            'postmark' => $this->send_postmark($message),
            'resend'   => $this->send_resend($message),
            'ses'      => $this->send_ses($message),
            default    => throw new \InvalidArgumentException('system.mail.http.provider deve ser postmark, resend ou ses.'),
        };
    }

    private function send_postmark(message $message): void
    {
        $body = [
            'From'     => self::format($message->from),
            'To'       => implode(', ', array_map([self::class, 'format'], $message->to)),
            'Subject'  => $message->subject,
            'HtmlBody' => $message->html,
            'TextBody' => $message->text,
        ];

        if ($message->cc !== []) {
            $body['Cc'] = implode(', ', array_map([self::class, 'format'], $message->cc));
        }

        if ($message->bcc !== []) {
            $body['Bcc'] = implode(', ', array_map([self::class, 'format'], $message->bcc));
        }

        if ($message->replyTo !== []) {
            $body['ReplyTo'] = implode(', ', array_map([self::class, 'format'], $message->replyTo));
        }

        if (!empty($this->config['message_stream'])) {
            $body['MessageStream'] = (string) $this->config['message_stream'];
        }

        foreach (self::encoded_attachments($message) as $attachment) {
            $body['Attachments'][] = ['Name' => $attachment['name'], 'Content' => $attachment['content'], 'ContentType' => $attachment['mime']];
        }

        $response = http::with_headers([
            'Accept'                  => 'application/json',
            'X-Postmark-Server-Token' => $this->token(),
        ])->timeout(30)->post($this->endpoint('https://api.postmarkapp.com') . '/email', $body);

        // Postmark answers 200 with ErrorCode 0 when it accepted the message.
        if ($response->failed() || (int) ($response->json('ErrorCode') ?? 0) !== 0) {
            throw self::failure('Postmark', $response);
        }
    }

    private function send_resend(message $message): void
    {
        $body = [
            'from'    => self::format($message->from),
            'to'      => array_map([self::class, 'format'], $message->to),
            'subject' => $message->subject,
            'html'    => $message->html,
            'text'    => $message->text,
        ];

        if ($message->cc !== []) {
            $body['cc'] = array_map([self::class, 'format'], $message->cc);
        }

        if ($message->bcc !== []) {
            $body['bcc'] = array_map([self::class, 'format'], $message->bcc);
        }

        if ($message->replyTo !== []) {
            $body['reply_to'] = array_map([self::class, 'format'], $message->replyTo);
        }

        foreach (self::encoded_attachments($message) as $attachment) {
            $body['attachments'][] = ['filename' => $attachment['name'], 'content' => $attachment['content'], 'content_type' => $attachment['mime']];
        }

        $response = http::with_token($this->token())->timeout(30)->post($this->endpoint('https://api.resend.com') . '/emails', $body);

        if ($response->failed()) {
            throw self::failure('Resend', $response);
        }
    }

    /**
     * SES v2 receives the whole email as text (MIME, the format emails have on the network). The
     * blind copies go only in Destination, never in the text. The request is signed with AWS
     * Signature V4.
     */
    private function send_ses(message $message): void
    {
        foreach (['key', 'secret'] as $required) {
            if (empty($this->config[$required])) {
                throw new \RuntimeException("system.mail.http.{$required} é obrigatório para o SES.");
            }
        }

        $region = (string) ($this->config['region'] ?? 'us-east-1') ?: 'us-east-1';

        // PHPMailer writes the MIME text the same way as for SMTP: without the Bcc line.
        $mime = smtp_driver::compose($message);
        $mime->isSMTP();
        $mime->preSend();

        $list = static fn (array $addresses): array => array_map(static fn (array $a) => $a['address'], $addresses);

        $body = [
            'Destination' => array_filter([
                'ToAddresses'  => $list($message->to),
                'CcAddresses'  => $list($message->cc),
                'BccAddresses' => $list($message->bcc),
            ]),
            'Content' => ['Raw' => ['Data' => base64_encode($mime->getSentMIMEMessage())]],
        ];

        $base = $this->endpoint("https://email.{$region}.amazonaws.com");
        $path = '/v2/email/outbound-emails';
        $host = (string) parse_url($base, PHP_URL_HOST);
        $time = time();
        $date = gmdate('Ymd\THis\Z', $time);

        // The http client sends json_encode($body): the signature uses that same text.
        $authorization = aws_signature::authorization(
            (string) $this->config['key'],
            (string) $this->config['secret'],
            $region,
            'ses',
            'POST',
            $path,
            '',
            ['host' => $host, 'x-amz-date' => $date],
            hash('sha256', (string) json_encode($body)),
            $time
        );

        $response = http::with_headers([
            'X-Amz-Date'    => $date,
            'Authorization' => $authorization,
        ])->timeout(30)->post($base . $path, $body);

        if ($response->failed()) {
            throw self::failure('SES', $response);
        }
    }

    // Helpers

    private function token(): string
    {
        $token = (string) ($this->config['token'] ?? '');

        if ($token === '') {
            throw new \RuntimeException('system.mail.http.token é obrigatório para este provedor.');
        }

        return $token;
    }

    private function endpoint(string $default): string
    {
        return rtrim((string) ($this->config['endpoint'] ?? '') ?: $default, '/');
    }

    /**
     * @return list<array{name: string, mime: string, content: string}>
     */
    private static function encoded_attachments(message $message): array
    {
        $list = [];

        foreach ($message->attachments as $attachment) {
            $content = message::attachment_content($attachment);
            $list[]  = ['name' => $attachment['name'], 'mime' => message::attachment_mime($attachment, $content), 'content' => base64_encode($content)];
        }

        return $list;
    }

    /** "Name" <address>, or just the address. */
    private static function format(array $address): string
    {
        $name = str_replace(['"', '\\'], '', $address['name']);

        return $name === '' ? $address['address'] : "\"{$name}\" <{$address['address']}>";
    }

    private static function failure(string $provider, response $response): \RuntimeException
    {
        $detail = mb_substr(trim(strip_tags($response->body())), 0, 300);

        return new \RuntimeException("{$provider} recusou o e-mail (HTTP {$response->status()}): {$detail}");
    }
}
