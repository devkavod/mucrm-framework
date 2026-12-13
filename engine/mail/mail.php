<?php

namespace MUCRM\engine\mail;

use MUCRM\engine\template\view;

/**
 * Base dos e-mails: cada e-mail define a view, o assunto e os dados.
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
 *   mailer::send($customer->email, new invoice_mail($invoice));    // agora
 *   mailer::queue($customer->email, new invoice_mail($invoice));   // pela fila
 *
 * O texto puro sai do HTML; para escrever o seu, defina text_view().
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
     * View do corpo do e-mail.
     */
    abstract public function view(): string;

    /**
     * Assunto do e-mail.
     */
    abstract public function subject(): string;

    /**
     * Dados passados para a view.
     *
     * @return array<string, mixed>
     */
    abstract public function data(): array;

    /**
     * View do texto puro (opcional). Sem ela, o texto é gerado do HTML.
     */
    public function text_view(): ?string
    {
        return null;
    }

    /**
     * Remetente próprio deste e-mail: ['address' => ..., 'name' => ...].
     * Sem ele, vale system.mail.from.
     *
     * @return array{address: string, name?: string}|null
     */
    public function from(): ?array
    {
        return null;
    }

    /**
     * HTML final do e-mail.
     */
    public function render(): string
    {
        return view::render(
            $this->view(),
            $this->data()
        );
    }

    // ------------------------------------------------------------------
    // Destinatários e anexos (encadeáveis, no construtor ou de fora)
    // ------------------------------------------------------------------

    /**
     * @param string|array<int|string, string> $address 'a@b.com', lista ou ['a@b.com' => 'Nome'].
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

    /** Cópia oculta: os outros destinatários não veem. */
    public function bcc(string|array $address, ?string $name = null): static
    {
        array_push($this->mailBcc, ...self::normalize($address, $name));

        return $this;
    }

    /** Para onde vai a resposta do cliente. */
    public function reply_to(string|array $address, ?string $name = null): static
    {
        array_push($this->mailReplyTo, ...self::normalize($address, $name));

        return $this;
    }

    /**
     * Anexa um arquivo do servidor. O arquivo precisa existir agora.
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
     * Anexa um conteúdo gerado na hora (PDF da fatura, CSV de um relatório).
     */
    public function attach_data(string $content, string $name, ?string $mime = null): static
    {
        $this->mailAttachments[] = ['name' => $name, 'mime' => $mime, 'content' => $content];

        return $this;
    }

    /**
     * Anexa um arquivo do storage (disco local ou S3), lido no momento do envio.
     */
    public function attach_from_storage(string $path, ?string $name = null, ?string $disk = null): static
    {
        $this->mailAttachments[] = ['name' => $name ?? basename($path), 'mime' => null, 'storage_path' => $path, 'disk' => $disk];

        return $this;
    }

    /**
     * Monta a mensagem pronta: renderiza o HTML uma vez e gera o texto.
     *
     * @param string|array<int|string, string> $to Destinatários além dos de to().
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
