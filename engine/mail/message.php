<?php

namespace MUCRM\engine\mail;

use MUCRM\engine\support\storage;

/**
 * An email ready to send: sender, recipients, subject, HTML, text and attachments.
 * It is only data: it becomes an array for the queue (to_array) and comes back
 * in the worker (from_array). Drivers receive this class, not the mail object.
 */
final class message
{
    /** @var array{address: string, name: string}|null */
    public ?array $from = null;

    /** @var list<array{address: string, name: string}> */
    public array $to = [];

    /** @var list<array{address: string, name: string}> */
    public array $cc = [];

    /** @var list<array{address: string, name: string}> */
    public array $bcc = [];

    /** @var list<array{address: string, name: string}> */
    public array $replyTo = [];

    public string $subject = '';

    public string $html = '';

    public string $text = '';

    /**
     * Attachments: name and mime (file type), plus where the content comes from: path (a file on the
     * server), content (the bytes) or storage_path + disk (a storage file, read when sending).
     *
     * @var list<array{name: string, mime: ?string, path?: string, content?: string, storage_path?: string, disk?: ?string}>
     */
    public array $attachments = [];

    /**
     * Checks an address. The name loses its line breaks, which could add a header to the email.
     *
     * @return array{address: string, name: string}
     */
    public static function address(string $address, ?string $name = null): array
    {
        $address = trim($address);

        if (filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
            throw new \InvalidArgumentException("Endereço de e-mail inválido: [{$address}].");
        }

        $name = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', (string) $name));

        return ['address' => $address, 'name' => $name];
    }

    /**
     * Recipients in accepted shapes: 'a@b.com', ['a@b.com', 'c@d.com'] or
     * ['a@b.com' => 'Name', 'c@d.com' => 'Other'].
     *
     * @param string|array<int|string, string> $recipients
     * @return list<array{address: string, name: string}>
     */
    public static function addresses(string|array $recipients): array
    {
        if (is_string($recipients)) {
            return trim($recipients) === '' ? [] : [self::address($recipients)];
        }

        $list = [];

        foreach ($recipients as $key => $value) {
            $list[] = is_string($key) ? self::address($key, (string) $value) : self::address((string) $value);
        }

        return $list;
    }

    /**
     * Every address that receives (to, cc and bcc), without duplicates.
     *
     * @return list<string>
     */
    public function recipients(): array
    {
        $all = array_merge($this->to, $this->cc, $this->bcc);

        return array_values(array_unique(array_map(fn (array $a) => strtolower($a['address']), $all)));
    }

    /**
     * The bytes of the attachment.
     *
     * @param array{name: string, mime: ?string, path?: string, content?: string, storage_path?: string, disk?: ?string} $attachment
     */
    public static function attachment_content(array $attachment): string
    {
        if (isset($attachment['content'])) {
            return $attachment['content'];
        }

        if (isset($attachment['path'])) {
            $content = is_file($attachment['path']) ? file_get_contents($attachment['path']) : false;

            if ($content === false) {
                throw new \RuntimeException("Anexo não encontrado: {$attachment['path']}");
            }

            return $content;
        }

        if (isset($attachment['storage_path'])) {
            $content = storage::get($attachment['storage_path'], $attachment['disk'] ?? null);

            if ($content === null) {
                throw new \RuntimeException("Anexo não encontrado no storage: {$attachment['storage_path']}");
            }

            return $content;
        }

        throw new \RuntimeException("Anexo [{$attachment['name']}] sem origem.");
    }

    /**
     * File type (MIME) of the attachment: the one given, or the one found by its content.
     *
     * @param array{name: string, mime: ?string} $attachment
     */
    public static function attachment_mime(array $attachment, string $content): string
    {
        if (!empty($attachment['mime'])) {
            return $attachment['mime'];
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($content);

        return is_string($mime) && $mime !== '' ? $mime : 'application/octet-stream';
    }

    /**
     * A copy with the content of the server files inside it. The worker may run on another machine,
     * or after a temporary file was deleted. Storage files stay as a path, because every server can
     * read the storage.
     */
    public function with_embedded_files(): self
    {
        $copy = clone $this;

        foreach ($copy->attachments as $i => $attachment) {
            if (isset($attachment['path'])) {
                $content = self::attachment_content($attachment);

                $copy->attachments[$i] = [
                    'name'    => $attachment['name'],
                    'mime'    => self::attachment_mime($attachment, $content),
                    'content' => $content,
                ];
            }
        }

        return $copy;
    }

    /**
     * The message as an array, so it can go on the queue as JSON (the attachments become base64 text).
     *
     * @return array<string, mixed>
     */
    public function to_array(): array
    {
        $attachments = [];

        foreach ($this->attachments as $attachment) {
            if (isset($attachment['content'])) {
                $attachment['content'] = base64_encode($attachment['content']);
                $attachment['base64']  = true;
            }

            $attachments[] = $attachment;
        }

        return [
            'from'        => $this->from,
            'to'          => $this->to,
            'cc'          => $this->cc,
            'bcc'         => $this->bcc,
            'reply_to'    => $this->replyTo,
            'subject'     => $this->subject,
            'html'        => $this->html,
            'text'        => $this->text,
            'attachments' => $attachments,
        ];
    }

    /**
     * Builds the message from the array of to_array(), checking the addresses again.
     *
     * @param array<string, mixed> $data
     */
    public static function from_array(array $data): self
    {
        $message = new self();
        $list    = static fn (mixed $items): array => array_map(
            static fn (array $a) => self::address((string) ($a['address'] ?? ''), (string) ($a['name'] ?? '')),
            is_array($items) ? array_values(array_filter($items, 'is_array')) : []
        );

        $message->from    = is_array($data['from'] ?? null) ? self::address((string) ($data['from']['address'] ?? ''), (string) ($data['from']['name'] ?? '')) : null;
        $message->to      = $list($data['to'] ?? []);
        $message->cc      = $list($data['cc'] ?? []);
        $message->bcc     = $list($data['bcc'] ?? []);
        $message->replyTo = $list($data['reply_to'] ?? []);
        $message->subject = (string) ($data['subject'] ?? '');
        $message->html    = (string) ($data['html'] ?? '');
        $message->text    = (string) ($data['text'] ?? '');

        foreach (is_array($data['attachments'] ?? null) ? $data['attachments'] : [] as $attachment) {
            if (!is_array($attachment)) {
                continue;
            }

            if (!empty($attachment['base64']) && isset($attachment['content'])) {
                $decoded = base64_decode((string) $attachment['content'], true);

                if ($decoded === false) {
                    throw new \RuntimeException("Anexo [{$attachment['name']}] com base64 inválido.");
                }

                $attachment['content'] = $decoded;
            }

            unset($attachment['base64']);
            $attachment['name'] = (string) ($attachment['name'] ?? 'anexo');
            $attachment['mime'] = isset($attachment['mime']) ? (string) $attachment['mime'] : null;

            $message->attachments[] = $attachment;
        }

        return $message;
    }
}
