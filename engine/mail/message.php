<?php

namespace MUCRM\engine\mail;

use MUCRM\engine\support\storage;

/**
 * E-mail pronto para envio: remetente, destinatários, assunto, HTML, texto e anexos.
 * É só dado: vira array para a fila (to_array) e volta no worker (from_array).
 * Os drivers recebem esta classe, não o objeto mail.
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
     * Anexos: name e mime, mais uma origem — path (arquivo do servidor), content
     * (bytes) ou storage_path + disk (arquivo do storage, lido no envio).
     *
     * @var list<array{name: string, mime: ?string, path?: string, content?: string, storage_path?: string, disk?: ?string}>
     */
    public array $attachments = [];

    /**
     * Endereço validado. Nome sem quebra de linha (evita cabeçalho injetado).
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
     * Destinatários em formatos aceitos: 'a@b.com', ['a@b.com', 'c@d.com'] ou
     * ['a@b.com' => 'Nome', 'c@d.com' => 'Outro'].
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
     * Todos os endereços que recebem (to, cc e bcc), sem repetir.
     *
     * @return list<string>
     */
    public function recipients(): array
    {
        $all = array_merge($this->to, $this->cc, $this->bcc);

        return array_values(array_unique(array_map(fn (array $a) => strtolower($a['address']), $all)));
    }

    /**
     * Bytes do anexo, lidos da origem.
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
     * MIME do anexo: o informado ou o lido do conteúdo.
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
     * Cópia com os anexos de arquivo (path) trocados pelo conteúdo: o worker pode
     * rodar em outra máquina ou depois de o arquivo temporário sumir.
     * Anexos do storage continuam como referência (o storage é compartilhado).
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
     * Array para a fila (JSON): o conteúdo dos anexos vai em base64.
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
     * Refaz a mensagem a partir de to_array(), validando os endereços de novo.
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
