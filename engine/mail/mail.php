<?php

namespace MUCRM\engine\mail;

use MUCRM\engine\template\view;

/**
 * Base for emails: each mail defines the view, the subject and the data.
 *
 *   class invoice_mail extends mail
 *   {
 *       public function __construct(private invoice $invoice)
 *       {
 *           $this->bcc('financeiro@empresa.com.br')
 *                ->reply_to('cobranca@empresa.com.br', 'Cobrança')
 *                ->attach_from_storage($invoice->pdf_path, "fatura-{$invoice->number}.pdf");
 *       }
 *
 *       public function view(): string    { return 'emails.invoice'; }
 *       public function subject(): string { return "Fatura {$this->invoice->number}"; }
 *       public function data(): array     { return ['invoice' => $this->invoice]; }
 *   }
 *
 *   mailer::send($customer->email, new invoice_mail($invoice));    // now
 *   mailer::queue($customer->email, new invoice_mail($invoice));   // through the queue
 *
 * Plain text is generated from the HTML; to write your own, define text_view().
 */
abstract class mail
{
    /** @var list<array{address: string, name: string}> */
    private array $mailTo = [];

    /** @var list<array{address: string, name: string}> */
    private array $mailCc = [];

    /** @var list<array{address: string, name: string}> */
    private array $mailBcc = [];

    /** @var list<array{address: string, name: string}> */
    private array $mailReplyTo = [];

    /** @var list<array<string, mixed>> */
    private array $mailAttachments = [];

    /**
     * View for the email body.
     */
    abstract public function view(): string;

    /**
     * Email subject.
     */
    abstract public function subject(): string;

    /**
     * Data passed to the view.
     *
     * @return array<string, mixed>
     */
    abstract public function data(): array;

    /**
     * Plain-text view (optional). Without it, the text is generated from the HTML.
     */
    public function text_view(): ?string
    {
        return null;
    }

    /**
     * This email's own sender: ['address' => ..., 'name' => ...].
     * Without it, system.mail.from is used.
     *
     * @return array{address: string, name?: string}|null
     */
    public function from(): ?array
    {
        return null;
    }

    /**
     * Final HTML of the email.
     */
    public function render(): string
    {
        return view::render(
            $this->view(),
            $this->data()
        );
    }

    // Recipients and attachments (chainable, in the constructor or from outside)

    /**
     * @param string|array<int|string, string> $address 'a@b.com', a list, or ['a@b.com' => 'Name'].
     */
    public function to(string|array $address, ?string $name = null): static
    {
        array_push($this->mailTo, ...self::normalize($address, $name));

        return $this;
    }

    /** @param string|array<int|string, string> $address */
    public function cc(string|array $address, ?string $name = null): static
    {
        array_push($this->mailCc, ...self::normalize($address, $name));

        return $this;
    }

    /** Blind copy: the other recipients don't see it. */
    public function bcc(string|array $address, ?string $name = null): static
    {
        array_push($this->mailBcc, ...self::normalize($address, $name));

        return $this;
    }

    /** Where the customer's reply goes. */
    public function reply_to(string|array $address, ?string $name = null): static
    {
        array_push($this->mailReplyTo, ...self::normalize($address, $name));

        return $this;
    }

    /**
     * Attaches a file from the server. The file has to exist now.
     */
    public function attach(string $path, ?string $name = null, ?string $mime = null): static
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new \InvalidArgumentException("Anexo não encontrado: {$path}");
        }

        $this->mailAttachments[] = ['name' => $name ?? basename($path), 'mime' => $mime, 'path' => $path];

        return $this;
    }

    /**
     * Attaches content built on the spot (an invoice PDF, a report CSV).
     */
    public function attach_data(string $content, string $name, ?string $mime = null): static
    {
        $this->mailAttachments[] = ['name' => $name, 'mime' => $mime, 'content' => $content];

        return $this;
    }

    /**
     * Attaches a file from storage (local disk or S3), read at send time.
     */
    public function attach_from_storage(string $path, ?string $name = null, ?string $disk = null): static
    {
        $this->mailAttachments[] = ['name' => $name ?? basename($path), 'mime' => null, 'storage_path' => $path, 'disk' => $disk];

        return $this;
    }

    /**
     * Builds the finished message: renders the HTML once and generates the text.
     *
     * @param string|array<int|string, string> $to Recipients in addition to to().
     */
    public function build_message(string|array $to = []): message
    {
        $message = new message();

        $from = $this->from();

        if ($from === null && function_exists('config') && (string) config('system.mail.from.address') !== '') {
            $from = ['address' => (string) config('system.mail.from.address'), 'name' => (string) config('system.mail.from.name')];
        }

        $message->from    = $from === null ? null : message::address($from['address'], $from['name'] ?? '');
        $message->to      = array_merge(message::addresses($to), $this->mailTo);
        $message->cc      = $this->mailCc;
        $message->bcc     = $this->mailBcc;
        $message->replyTo = $this->mailReplyTo;

        if ($message->to === [] && $message->cc === [] && $message->bcc === []) {
            throw new \InvalidArgumentException('E-mail sem destinatário: informe o endereço no mailer ou em to().');
        }

        $message->subject = str_replace(["\r", "\n"], ' ', $this->subject());
        $message->html    = $this->render();
        $message->text    = $this->text_view() !== null
            ? view::render($this->text_view(), $this->data())
            : html_to_text::convert($message->html);

        foreach ($this->mailAttachments as $attachment) {
            $message->attachments[] = $attachment;
        }

        return $message;
    }

    /**
     * @param string|array<int|string, string> $address
     * @return list<array{address: string, name: string}>
     */
    private static function normalize(string|array $address, ?string $name): array
    {
        return is_string($address) ? [message::address($address, $name)] : message::addresses($address);
    }
}
