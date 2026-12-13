<?php

namespace MUCRM\Tests\mail;

use MUCRM\engine\core\config;
use MUCRM\engine\http\response;
use MUCRM\engine\mail\drivers\array_driver;
use MUCRM\engine\mail\drivers\http_driver;
use MUCRM\engine\mail\drivers\log_driver;
use MUCRM\engine\mail\drivers\mail_driver;
use MUCRM\engine\mail\drivers\smtp_driver;
use MUCRM\engine\mail\html_to_text;
use MUCRM\engine\mail\mail;
use MUCRM\engine\mail\mailer;
use MUCRM\engine\mail\message;
use MUCRM\engine\mail\send_mail_job;
use MUCRM\engine\notification\channel;
use MUCRM\engine\notification\notifiable;
use MUCRM\engine\notification\notification;
use MUCRM\engine\notification\notifier;
use MUCRM\engine\notification\send_notification_job;
use MUCRM\engine\queue\job;
use MUCRM\engine\queue\queue;
use MUCRM\engine\queue\queue_driver;
use MUCRM\engine\queue\worker;
use MUCRM\engine\support\aws_signature;
use MUCRM\engine\support\log;
use MUCRM\engine\support\storage;
use MUCRM\engine\testing\http_fake;
use MUCRM\engine\testing\mail_fake;
use MUCRM\engine\testing\queue_fake;
use PHPUnit\Framework\TestCase;

/** Fatura com PDF anexo e cópia oculta para o financeiro. */
class mt_invoice_mail extends mail
{
    public function __construct(private string $number, ?string $pdf = null)
    {
        $this->bcc('financeiro@empresa.com.br', 'Financeiro')
             ->reply_to('cobranca@empresa.com.br', 'Cobrança');

        if ($pdf !== null) {
            $this->attach_data($pdf, "fatura-{$number}.pdf", 'application/pdf');
        }
    }

    public function view(): string
    {
        return 'mails.invoice';
    }

    public function subject(): string
    {
        return "Fatura {$this->number}";
    }

    public function data(): array
    {
        return ['number' => $this->number];
    }

    public function render(): string
    {
        return "<h1>Fatura {$this->number}</h1><p>Total: <strong>R$&nbsp;1.250,00</strong></p>"
            . '<p><a href="https://empresa.com.br/faturas/' . $this->number . '">Ver fatura</a></p>';
    }
}

/** E-mail com view de texto própria (themes/mails/mt_text.mucrm.php). */
class mt_text_view_mail extends mail
{
    public function view(): string
    {
        return 'mails.mt_text';
    }

    public function text_view(): ?string
    {
        return 'mails.mt_text_plain';
    }

    public function subject(): string
    {
        return 'Assunto';
    }

    public function data(): array
    {
        return ['customer' => 'Mercado Sol'];
    }
}

class mt_customer
{
    use notifiable;

    public function __construct(public string $email, public int $id = 7)
    {
    }

    public function route_notification_for_webhook(): string
    {
        return 'https://erp.empresa.com.br/hooks/invoice';
    }
}

class mt_invoice_issued extends notification
{
    public bool $queue = true;
    public string $onQueue = 'billing';

    public function __construct(private string $number)
    {
    }

    public function via(object $notifiable): array
    {
        return ['mail', 'webhook', 'database', 'audit'];
    }

    public function to_mail(object $notifiable): mail
    {
        return new mt_invoice_mail($this->number, '%PDF-1.4 fatura');
    }

    public function to_array(object $notifiable): array
    {
        return ['number' => $this->number, 'customer' => $notifiable->id];
    }
}

/** Fila na memória que o worker de verdade consome. */
class mt_memory_queue implements queue_driver
{
    /** @var list<object> */
    public array $rows = [];

    /** @var list<object> */
    public array $failed = [];

    public function push(job $job, int $delay = 0): bool
    {
        $this->rows[] = (object) [
            'id'       => count($this->rows) + 1,
            'queue'    => $job->queue,
            'payload'  => json_encode(queue::serialize_job($job), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'attempts' => 0,
            'delay'    => $delay,
        ];

        return true;
    }

    public function reserve(?string $queueName): ?object
    {
        foreach ($this->rows as $i => $row) {
            if ($queueName === null || $row->queue === $queueName) {
                unset($this->rows[$i]);
                $this->rows = array_values($this->rows);
                $row->attempts++;

                return $row;
            }
        }

        return null;
    }

    public function delete(object $jobRow): void
    {
    }

    public function release(object $jobRow, int $delaySeconds, string $error): void
    {
        $this->failed[] = $error;
    }

    public function fail(object $jobRow, string $error): bool
    {
        $this->failed[] = $error;

        return true;
    }
}

/**
 * E-mail completo: destinatários, anexos, texto puro, drivers, fila e notificação pela fila.
 */
class mail_test extends TestCase
{
    private mixed $mailConfig;
    private mixed $logConfig;
    private mixed $appKey;

    /** @var resource|null */
    private $stderr = null;

    protected function setUp(): void
    {
        $this->mailConfig = config('system.mail');
        $this->logConfig  = config('system.log');
        $this->appKey     = config('system.app_key');

        config::set('system.app_key', 'chave-do-teste-de-mail');
        config::set('system.mail', [
            'driver' => 'array',
            'from'   => ['address' => 'nao-responda@empresa.com.br', 'name' => 'Empresa'],
        ]);

        mailer::flush();
        array_driver::flush();
        mail_fake::clear();
        http_fake::clear();
        notifier::flush_for_test();
    }

    protected function tearDown(): void
    {
        config::set('system.mail', $this->mailConfig);
        config::set('system.log', $this->logConfig);
        config::set('system.app_key', $this->appKey);

        mailer::flush();
        array_driver::flush();
        mail_fake::clear();
        http_fake::clear();
        notifier::flush_for_test();
        log::use_stderr_for_test(null);

        if (queue_fake::active()) {
            queue_fake::clear();
        }

        queue::set_driver(null);
    }

    private function capture_log(): void
    {
        $this->stderr = fopen('php://memory', 'w+');
        log::use_stderr_for_test($this->stderr);
        config::set('system.log', ['driver' => 'stderr', 'format' => 'json', 'level' => 'debug']);
    }

    /** @return list<array<string, mixed>> */
    private function log_entries(): array
    {
        rewind($this->stderr);
        $lines = array_filter(explode("\n", (string) stream_get_contents($this->stderr)));

        return array_map(fn (string $line) => json_decode($line, true), array_values($lines));
    }

    private function sent(): message
    {
        $messages = array_driver::messages();
        $this->assertCount(1, $messages);

        return $messages[0];
    }

    // ------------------------------------------------------------------
    // Pronto quando (empresa-grande.md, item 11)
    // ------------------------------------------------------------------

    public function test_invoice_goes_through_the_queue_with_pdf_and_bcc(): void
    {
        $pdf   = "%PDF-1.4\n" . random_bytes(2048) . "\n%%EOF";
        $queue = new mt_memory_queue();
        queue::set_driver($queue);

        $this->assertTrue(mailer::queue(['cliente@mercadosol.com.br' => 'Mercado Sol'], new mt_invoice_mail('2026-0042', $pdf)));
        $this->assertSame([], array_driver::messages(), 'nada sai antes do worker');

        // O payload é JSON assinado, sem objeto serializado.
        $payload = json_decode($queue->rows[0]->payload, true);
        $this->assertSame(send_mail_job::class, $payload['job']);
        $this->assertSame('Fatura 2026-0042', $payload['data']['message']['subject']);
        $this->assertStringNotContainsString('O:', $queue->rows[0]->payload);
        $this->assertNotEmpty($payload['mac']);

        // Worker de verdade: confere a assinatura, aceita o job do motor e envia.
        (new worker('default', $queue))->run();

        $message = $this->sent();
        $this->assertSame([], $queue->failed);
        $this->assertSame([['address' => 'cliente@mercadosol.com.br', 'name' => 'Mercado Sol']], $message->to);
        $this->assertSame([['address' => 'financeiro@empresa.com.br', 'name' => 'Financeiro']], $message->bcc);
        $this->assertSame('cobranca@empresa.com.br', $message->replyTo[0]['address']);
        $this->assertSame('nao-responda@empresa.com.br', $message->from['address']);
        $this->assertSame('fatura-2026-0042.pdf', $message->attachments[0]['name']);
        $this->assertSame($pdf, message::attachment_content($message->attachments[0]), 'o PDF chega byte a byte');
        $this->assertStringContainsString('Total: R$ 1.250,00', $message->text);

        // Homologação: o mesmo envio com driver log só aparece no log.
        config::set('system.mail', ['driver' => 'log', 'from' => ['address' => 'nao-responda@empresa.com.br', 'name' => 'Empresa']]);
        $this->capture_log();
        array_driver::flush();

        mailer::queue('cliente@mercadosol.com.br', new mt_invoice_mail('2026-0042', $pdf));
        (new worker('default', $queue))->run();

        $this->assertSame([], array_driver::messages());
        $entry = $this->log_entries()[0];
        $this->assertStringContainsString('Fatura 2026-0042', $entry['message']);
        $this->assertSame(['cliente@mercadosol.com.br'], $entry['context']['to']);
        $this->assertSame(['financeiro@empresa.com.br'], $entry['context']['bcc']);
        $this->assertSame([['name' => 'fatura-2026-0042.pdf', 'mime' => 'application/pdf', 'bytes' => strlen($pdf)]], $entry['context']['attachments']);
    }

    // ------------------------------------------------------------------
    // Mensagem
    // ------------------------------------------------------------------

    public function test_recipients_in_every_format(): void
    {
        $mail = (new mt_invoice_mail('1'))
            ->to('ana@empresa.com.br')
            ->cc(['diretoria@empresa.com.br' => 'Diretoria', 'auditoria@empresa.com.br'])
            ->to(['b@empresa.com.br', 'c@empresa.com.br']);

        mailer::send('cliente@mercadosol.com.br', $mail);
        $message = $this->sent();

        $this->assertSame(['cliente@mercadosol.com.br', 'ana@empresa.com.br', 'b@empresa.com.br', 'c@empresa.com.br'], array_column($message->to, 'address'));
        $this->assertSame([['address' => 'diretoria@empresa.com.br', 'name' => 'Diretoria'], ['address' => 'auditoria@empresa.com.br', 'name' => '']], $message->cc);
        $this->assertCount(7, $message->recipients());

        // Só os do próprio e-mail, sem destinatário no mailer.
        array_driver::flush();
        mailer::send([], (new mt_invoice_mail('2'))->to('x@empresa.com.br'));
        $this->assertSame('x@empresa.com.br', $this->sent()->to[0]['address']);
    }

    public function test_invalid_input_is_refused(): void
    {
        foreach (['', 'sem-arroba', "a@b.com\r\nBcc: espiao@x.com", 'a@b'] as $bad) {
            try {
                message::address($bad);
                $this->fail("aceitou [{$bad}]");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        // Nome com quebra de linha não injeta cabeçalho.
        $this->assertSame('Ana Bcc: x', message::address('ana@empresa.com.br', "Ana\r\nBcc: x")['name']);

        // Sem nenhum destinatário.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('sem destinatário');

        $mail = new class extends mail {
            public function view(): string { return 'x'; }
            public function subject(): string { return "Linha 1\r\nBcc: a@b.com"; }
            public function data(): array { return []; }
            public function render(): string { return ''; }
        };

        mailer::send([], $mail);
    }

    public function test_subject_without_line_breaks_and_own_from(): void
    {
        $mail = new class extends mail {
            public function view(): string { return 'x'; }
            public function subject(): string { return "Pedido 10\r\nBcc: espiao@x.com"; }
            public function data(): array { return []; }
            public function render(): string { return '<p>ok</p>'; }
            public function from(): ?array { return ['address' => 'vendas@empresa.com.br', 'name' => 'Vendas']; }
        };

        mailer::send('cliente@mercadosol.com.br', $mail);

        $this->assertSame('Pedido 10  Bcc: espiao@x.com', $this->sent()->subject);
        $this->assertSame(['address' => 'vendas@empresa.com.br', 'name' => 'Vendas'], $this->sent()->from);
    }

    public function test_attachments_from_path_data_and_storage(): void
    {
        $dir  = sys_get_temp_dir() . '/mucrm_mail_' . bin2hex(random_bytes(3));
        mkdir($dir);
        $path = $dir . '/contrato.pdf';
        file_put_contents($path, "%PDF-1.4\ncontrato\n%%EOF");

        $stored = 'mail-tests/' . bin2hex(random_bytes(3)) . '/boleto.pdf';
        storage::put($stored, "%PDF-1.4\nboleto\n%%EOF", 'public');

        try {
            mailer::send('cliente@mercadosol.com.br', (new mt_invoice_mail('3'))
                ->attach($path)
                ->attach($path, 'contrato-assinado.pdf', 'application/pdf')
                ->attach_data("nome,total\nSol,10\n", 'resumo.csv', 'text/csv')
                ->attach_from_storage($stored, null, 'public'));

            $attachments = $this->sent()->attachments;

            $this->assertSame(['contrato.pdf', 'contrato-assinado.pdf', 'resumo.csv', 'boleto.pdf'], array_column($attachments, 'name'));
            $this->assertSame('application/pdf', message::attachment_mime($attachments[0], message::attachment_content($attachments[0])));
            $this->assertSame("%PDF-1.4\nboleto\n%%EOF", message::attachment_content($attachments[3]));

            // Para a fila: o arquivo do servidor vira conteúdo; o do storage segue como referência.
            $embedded = $this->sent()->with_embedded_files();
            $this->assertSame("%PDF-1.4\ncontrato\n%%EOF", $embedded->attachments[0]['content']);
            $this->assertArrayNotHasKey('path', $embedded->attachments[0]);
            $this->assertSame($stored, $embedded->attachments[3]['storage_path']);
            $this->assertArrayHasKey('path', $this->sent()->attachments[0], 'a mensagem original não muda');

            // O arquivo pode sumir depois de enfileirar.
            $roundTrip = message::from_array(json_decode(json_encode($embedded->to_array()), true));
            unlink($path);
            $this->assertSame("%PDF-1.4\ncontrato\n%%EOF", message::attachment_content($roundTrip->attachments[0]));
        } finally {
            @unlink($path);
            @rmdir($dir);
            storage::delete($stored, 'public');
        }

        $this->expectException(\InvalidArgumentException::class);
        (new mt_invoice_mail('4'))->attach($dir . '/nao-existe.pdf');
    }

    public function test_message_round_trip_and_tampered_payload(): void
    {
        $binary  = random_bytes(512);
        $message = (new mt_invoice_mail('5', $binary))->to('a@empresa.com.br')->build_message();
        $array   = json_decode(json_encode($message->to_array()), true);
        $back    = message::from_array($array);

        $this->assertSame($message->to, $back->to);
        $this->assertSame($message->bcc, $back->bcc);
        $this->assertSame($message->html, $back->html);
        $this->assertSame($message->text, $back->text);
        $this->assertSame($binary, $back->attachments[0]['content']);

        $array['bcc'][0]['address'] = 'nao-e-email';

        try {
            message::from_array($array);
            $this->fail('endereço inválido no payload deveria falhar');
        } catch (\InvalidArgumentException) {
        }

        $array['bcc'] = [];
        $array['attachments'][0]['content'] = '***';
        $this->expectException(\RuntimeException::class);
        message::from_array($array);
    }

    // ------------------------------------------------------------------
    // Texto puro
    // ------------------------------------------------------------------

    public function test_text_generated_from_html(): void
    {
        $html = <<<'HTML'
            <html><head><title>x</title><style>p{color:red}</style></head><body>
            <script>alert(1)</script>
            <h1>Pedido   nº 10</h1>
            <p>Olá, <b>Ana</b>!<br>Seu pedido saiu.</p>
            <ul><li>Mesa</li><li>Cadeira &amp; banco</li></ul>
            <table><tr><td>Total</td><td>R$&nbsp;10,00</td></tr></table>
            <p><a href="https://empresa.com.br/p/10">Acompanhar</a> ou
            <a href="https://empresa.com.br">https://empresa.com.br</a>
            <a href="mailto:sac@empresa.com.br">fale conosco</a> <a href="#topo">topo</a></p>
            <!-- comentário --><hr>
            <p>Empresa LTDA</p>
            </body></html>
            HTML;

        $this->assertSame(
            "Pedido nº 10\n\nOlá, Ana!\nSeu pedido saiu.\n\n- Mesa\n- Cadeira & banco\n\nTotal R$ 10,00\n\n"
            . "Acompanhar (https://empresa.com.br/p/10) ou\nhttps://empresa.com.br\nfale conosco (sac@empresa.com.br) topo\n\n----------\n\nEmpresa LTDA",
            html_to_text::convert($html)
        );
        $this->assertSame('', html_to_text::convert(''));
    }

    public function test_text_view_is_used_when_defined(): void
    {
        $dir = base_path('themes/mails');

        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }

        file_put_contents($dir . '/mt_text.mucrm.php', '<p>HTML para <?= $customer ?></p>');
        file_put_contents($dir . '/mt_text_plain.mucrm.php', 'Texto escrito à mão para <?= $customer ?>.');

        try {
            mailer::send('a@empresa.com.br', new mt_text_view_mail());

            $this->assertSame('<p>HTML para Mercado Sol</p>', trim($this->sent()->html));
            $this->assertSame('Texto escrito à mão para Mercado Sol.', trim($this->sent()->text));
        } finally {
            @unlink($dir . '/mt_text.mucrm.php');
            @unlink($dir . '/mt_text_plain.mucrm.php');
        }
    }

    // ------------------------------------------------------------------
    // Drivers
    // ------------------------------------------------------------------

    public function test_driver_comes_from_config(): void
    {
        $cases = [
            ['driver' => 'smtp', 'class' => smtp_driver::class],
            ['driver' => 'log', 'class' => log_driver::class],
            ['driver' => 'array', 'class' => array_driver::class],
            ['driver' => 'http', 'class' => http_driver::class],
            ['driver' => 'LOG', 'class' => log_driver::class],
            ['mailer' => 'log', 'class' => log_driver::class],   // chave antiga
            ['class' => smtp_driver::class],                     // sem chave: smtp
        ];

        foreach ($cases as $case) {
            $class = $case['class'];
            unset($case['class']);
            config::set('system.mail', $case);

            $this->assertInstanceOf($class, mailer::driver(), json_encode($case));
        }

        config::set('system.mail', ['driver' => 'carrier_pigeon']);

        try {
            mailer::driver();
            $this->fail('driver desconhecido deveria falhar');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('carrier_pigeon', $e->getMessage());
        }

        // Driver do app.
        $custom = new class implements mail_driver {
            public array $got = [];
            public function send(message $message): void { $this->got[] = $message->subject; }
        };
        mailer::extend('carrier_pigeon', fn (array $config) => $custom);
        config::set('system.mail', ['driver' => 'carrier_pigeon', 'from' => ['address' => 'a@empresa.com.br', 'name' => '']]);

        mailer::send('b@empresa.com.br', new mt_invoice_mail('6'));
        $this->assertSame(['Fatura 6'], $custom->got);

        // use_driver() vence o config.
        mailer::use_driver(new array_driver());
        mailer::send('b@empresa.com.br', new mt_invoice_mail('7'));
        $this->assertSame('Fatura 7', $this->sent()->subject);
    }

    public function test_smtp_driver_talks_to_a_real_smtp_server(): void
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $port  = (int) substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);

        $output = sys_get_temp_dir() . '/mucrm_smtp_' . bin2hex(random_bytes(3)) . '.json';
        $ready  = $output . '.ready';
        $sink   = proc_open([PHP_BINARY, __DIR__ . '/fixtures/smtp_sink.php', (string) $port, $output, $ready], [], $pipes);

        try {
            for ($i = 0; $i < 100 && !is_file($ready); $i++) {
                usleep(50_000);
            }

            $this->assertFileExists($ready, 'o servidor SMTP de teste não subiu');

            $driver = new smtp_driver(['host' => '127.0.0.1', 'port' => $port, 'scheme' => '', 'username' => '']);
            $driver->send((new mt_invoice_mail('8', "%PDF-1.4\nfatura\n%%EOF"))
                ->to('cliente@mercadosol.com.br', 'Mercado Sol')
                ->cc('gerente@mercadosol.com.br')
                ->build_message());

            for ($i = 0; $i < 100 && !is_file($output); $i++) {
                usleep(50_000);
            }

            $received = json_decode((string) file_get_contents($output), true);
        } finally {
            proc_close($sink);
            @unlink($output);
            @unlink($ready);
        }

        $this->assertSame('<nao-responda@empresa.com.br>', $received['mail_from']);
        // A cópia oculta recebe (RCPT TO), mas não aparece no cabeçalho.
        $this->assertSame(['<cliente@mercadosol.com.br>', '<gerente@mercadosol.com.br>', '<financeiro@empresa.com.br>'], $received['rcpt_to']);
        $this->assertStringNotContainsStringIgnoringCase('financeiro@empresa.com.br', $received['data']);
        $this->assertStringContainsString('Reply-To: =?utf-8?Q?Cobran=C3=A7a?= <cobranca@empresa.com.br>', $received['data']);
        $this->assertStringContainsString('Content-Type: multipart/', $received['data']);
        $this->assertStringContainsString('Content-Type: text/plain', $received['data']);
        $this->assertStringContainsString('filename=fatura-8.pdf', $received['data']);
        $this->assertStringContainsString(base64_encode("%PDF-1.4\nfatura\n%%EOF"), str_replace("\r\n", '', $received['data']));
    }

    public function test_smtp_compose_needs_a_sender(): void
    {
        $message = (new mt_invoice_mail('9'))->to('a@empresa.com.br')->build_message();
        $message->from = null;

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('sem remetente');
        smtp_driver::compose($message);
    }

    public function test_postmark_request(): void
    {
        http_fake::fake(['*' => ['body' => '{"ErrorCode":0,"Message":"OK"}', 'status' => 200]]);

        $driver = new http_driver(['provider' => 'postmark', 'token' => 'tok-123', 'message_stream' => 'faturas']);
        $driver->send((new mt_invoice_mail('10', '%PDF-1.4'))->to('cliente@mercadosol.com.br', 'Mercado "Sol"')->build_message());

        $request = http_fake::recorded()[0];
        $this->assertSame('POST', $request['method']);
        $this->assertSame('https://api.postmarkapp.com/email', $request['url']);
        $this->assertSame('tok-123', $request['headers']['X-Postmark-Server-Token']);
        $this->assertSame('"Empresa" <nao-responda@empresa.com.br>', $request['data']['From']);
        $this->assertSame('"Mercado Sol" <cliente@mercadosol.com.br>', $request['data']['To']);
        $this->assertSame('"Financeiro" <financeiro@empresa.com.br>', $request['data']['Bcc']);
        $this->assertSame('faturas', $request['data']['MessageStream']);
        $this->assertSame([['Name' => 'fatura-10.pdf', 'Content' => base64_encode('%PDF-1.4'), 'ContentType' => 'application/pdf']], $request['data']['Attachments']);
        $this->assertStringContainsString('Total: R$ 1.250,00', $request['data']['TextBody']);

        // 200 com ErrorCode diferente de zero também é recusa.
        http_fake::fake(['*' => ['body' => '{"ErrorCode":300,"Message":"Invalid email request"}', 'status' => 200]]);

        try {
            $driver->send((new mt_invoice_mail('11'))->to('a@empresa.com.br')->build_message());
            $this->fail('Postmark recusou e o driver não percebeu');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Invalid email request', $e->getMessage());
        }
    }

    public function test_resend_request_and_failure(): void
    {
        http_fake::fake(['*' => ['body' => '{"id":"abc"}', 'status' => 200]]);

        (new http_driver(['provider' => 'resend', 'token' => 're_123', 'endpoint' => 'https://proxy.empresa.com.br/resend/']))
            ->send((new mt_invoice_mail('12', '%PDF'))->to('cliente@mercadosol.com.br')->cc('b@empresa.com.br')->build_message());

        $request = http_fake::recorded()[0];
        $this->assertSame('https://proxy.empresa.com.br/resend/emails', $request['url']);
        $this->assertSame('Bearer re_123', $request['headers']['Authorization']);
        $this->assertSame(['cliente@mercadosol.com.br'], $request['data']['to']);
        $this->assertSame(['b@empresa.com.br'], $request['data']['cc']);
        $this->assertSame(['"Financeiro" <financeiro@empresa.com.br>'], $request['data']['bcc']);
        $this->assertSame(['"Cobrança" <cobranca@empresa.com.br>'], $request['data']['reply_to']);
        $this->assertSame('fatura-12.pdf', $request['data']['attachments'][0]['filename']);

        http_fake::fake(['*' => ['body' => '{"message":"domínio não verificado"}', 'status' => 422]]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('HTTP 422');
        (new http_driver(['provider' => 'resend', 'token' => 're_123']))->send((new mt_invoice_mail('13'))->to('a@empresa.com.br')->build_message());
    }

    public function test_ses_request_is_signed_and_hides_bcc(): void
    {
        http_fake::fake(['*' => ['body' => '{"MessageId":"x"}', 'status' => 200]]);

        (new http_driver(['provider' => 'ses', 'key' => 'AKIDEXEMPLO', 'secret' => 'segredo', 'region' => 'sa-east-1']))
            ->send((new mt_invoice_mail('14', '%PDF-1.4 ses'))->to('cliente@mercadosol.com.br')->build_message());

        $request = http_fake::recorded()[0];
        $this->assertSame('https://email.sa-east-1.amazonaws.com/v2/email/outbound-emails', $request['url']);
        $this->assertSame(['cliente@mercadosol.com.br'], $request['data']['Destination']['ToAddresses']);
        $this->assertSame(['financeiro@empresa.com.br'], $request['data']['Destination']['BccAddresses']);
        $this->assertArrayNotHasKey('CcAddresses', $request['data']['Destination']);

        $mime = base64_decode($request['data']['Content']['Raw']['Data']);
        $this->assertStringContainsString('Subject: Fatura 14', $mime);
        $this->assertStringContainsString('filename=fatura-14.pdf', $mime);
        $this->assertStringNotContainsString('financeiro@empresa.com.br', $mime);

        // A assinatura confere com o corpo exato que o cliente http manda.
        $date     = $request['headers']['X-Amz-Date'];
        $time     = gmmktime((int) substr($date, 9, 2), (int) substr($date, 11, 2), (int) substr($date, 13, 2), (int) substr($date, 4, 2), (int) substr($date, 6, 2), (int) substr($date, 0, 4));
        $expected = aws_signature::authorization('AKIDEXEMPLO', 'segredo', 'sa-east-1', 'ses', 'POST', '/v2/email/outbound-emails', '',
            ['host' => 'email.sa-east-1.amazonaws.com', 'x-amz-date' => $date], hash('sha256', (string) json_encode($request['data'])), $time);

        $this->assertSame($expected, $request['headers']['Authorization']);
        $this->assertStringContainsString('/sa-east-1/ses/aws4_request', $expected);
    }

    public function test_http_driver_configuration_errors(): void
    {
        $message = (new mt_invoice_mail('15'))->to('a@empresa.com.br')->build_message();

        foreach ([
            [['provider' => 'mailgun'], 'postmark, resend ou ses'],
            [['provider' => 'postmark'], 'token'],
            [['provider' => 'ses', 'key' => 'k'], 'secret'],
        ] as [$config, $expected]) {
            try {
                (new http_driver($config))->send($message);
                $this->fail('deveria falhar: ' . json_encode($config));
            } catch (\RuntimeException|\InvalidArgumentException $e) {
                $this->assertStringContainsString($expected, $e->getMessage());
            }
        }
    }

    public function test_aws_signature_matches_aws_reference(): void
    {
        // Exemplo da documentação da AWS (GET Object com Range), o mesmo do teste do S3.
        $empty = hash('sha256', '');
        $auth  = aws_signature::authorization('AKIAIOSFODNN7EXAMPLE', 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY', 'us-east-1', 's3', 'GET', '/test.txt', '', [
            'host'                 => 'examplebucket.s3.amazonaws.com',
            'range'                => 'bytes=0-9',
            'x-amz-content-sha256' => $empty,
            'x-amz-date'           => '20130524T000000Z',
        ], $empty, gmmktime(0, 0, 0, 5, 24, 2013));

        $this->assertStringEndsWith('Signature=f0e8bdb87c964420e857bd35b5d6ed310bd44f0170aba48dd91039c6036bdb41', $auth);
    }

    // ------------------------------------------------------------------
    // Fila e fake
    // ------------------------------------------------------------------

    public function test_queue_uses_configured_queue_and_delay(): void
    {
        queue_fake::fake();
        config::set('system.mail', ['driver' => 'array', 'queue' => 'emails', 'from' => ['address' => 'a@empresa.com.br', 'name' => '']]);

        mailer::queue('b@empresa.com.br', new mt_invoice_mail('16'), 120);
        mailer::queue('b@empresa.com.br', new mt_invoice_mail('17'), 0, 'urgente');

        $pushed = queue_fake::instance()->pushed();
        $this->assertSame('emails', $pushed[0]['job']->queue);
        $this->assertSame(120, $pushed[0]['delay']);
        $this->assertSame('urgente', $pushed[1]['job']->queue);
        $this->assertInstanceOf(send_mail_job::class, $pushed[0]['job']);

        // O job roda sozinho, com o dado do payload.
        $pushed[0]['job']->handle();
        $this->assertSame('Fatura 16', $this->sent()->subject);
    }

    public function test_job_without_message_fails_and_logs_without_body(): void
    {
        try {
            (new send_mail_job([]))->handle();
            $this->fail('job sem mensagem deveria falhar');
        } catch (\RuntimeException) {
        }

        $this->capture_log();
        (new send_mail_job(['message' => ['subject' => 'Holerite', 'html' => 'salário: 10.000', 'to' => [['address' => 'a@b.com']]]]))->failed(new \RuntimeException('SMTP fora'));

        $entry = $this->log_entries()[0];
        $this->assertSame('Holerite', $entry['context']['subject']);
        $this->assertSame(1, $entry['context']['recipients']);
        $this->assertStringNotContainsString('10.000', json_encode($entry));
    }

    public function test_mail_fake_records_sent_and_queued(): void
    {
        mail_fake::fake();
        queue_fake::fake();

        mailer::send('ana@empresa.com.br', new mt_invoice_mail('18'));
        mailer::queue('bia@empresa.com.br', new mt_invoice_mail('19', '%PDF'));

        mail_fake::assert_sent_count(1);
        mail_fake::assert_sent_to('ana@empresa.com.br');
        mail_fake::assert_sent_to('financeiro@empresa.com.br');   // bcc conta
        mail_fake::assert_queued_count(1);
        mail_fake::assert_queued_to('financeiro@empresa.com.br');
        $this->assertSame('fatura-19.pdf', mail_fake::queued()[0]['message']->attachments[0]['name']);
        $this->assertSame([], queue_fake::instance()->pushed(), 'com o fake, nada vai para a fila');

        try {
            mail_fake::assert_queued_to('ana@empresa.com.br');
            $this->fail('ana não estava na fila');
        } catch (\RuntimeException) {
        }
    }

    // ------------------------------------------------------------------
    // Notificação pela fila
    // ------------------------------------------------------------------

    public function test_queued_notification_sends_only_data_to_the_queue(): void
    {
        mail_fake::fake();
        $queue = new mt_memory_queue();
        queue::set_driver($queue);

        $audit = [];
        notifier::extend('audit', new class ($audit) implements channel {
            public function __construct(private array &$audit) {}
            public function send(object $notifiable, notification $notification): void { $this->audit[] = 'na hora'; }
        });

        (new mt_customer('cliente@mercadosol.com.br'))->notify(new mt_invoice_issued('2026-0050'));

        // mail: pela fila do mailer (o fake grava); audit: canal do app, na hora.
        mail_fake::assert_queued_to('cliente@mercadosol.com.br');
        mail_fake::assert_sent_count(0);
        $this->assertSame(['na hora'], $audit);
        $this->assertSame([], notifier::failures());

        // webhook e database: um job por canal, só com dados, na fila billing.
        $this->assertCount(2, $queue->rows);
        $payloads = array_map(fn (object $row) => json_decode($row->payload, true), $queue->rows);

        $this->assertSame(['billing', 'billing'], array_column($queue->rows, 'queue'));
        $this->assertSame([send_notification_job::class, send_notification_job::class], array_column($payloads, 'job'));
        $this->assertSame('webhook', $payloads[0]['data']['channel']);
        $prepared = $payloads[0]['data']['prepared'];
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $prepared['id']);
        unset($prepared['id']);
        $this->assertSame([
            'url'     => 'https://erp.empresa.com.br/hooks/invoice',
            'method'  => 'POST',
            'payload' => ['number' => '2026-0050', 'customer' => 7],
            'headers' => [],
            'tries'   => 5,
            'backoff' => [30, 120, 600, 3600],
        ], $prepared);
        $this->assertSame('database', $payloads[1]['data']['channel']);
        $this->assertSame(mt_customer::class, $payloads[1]['data']['prepared']['notifiable_type']);
        $this->assertSame('7', $payloads[1]['data']['prepared']['notifiable_id']);

        // O worker entrega o webhook; a resposta 500 volta para a fila (tentar de novo).
        notifier::extend('database', new class implements \MUCRM\engine\notification\queueable_channel {
            public static array $rows = [];
            public function send(object $notifiable, notification $notification): void {}
            public function queue(object $notifiable, notification $notification): void {}
            public function deliver(array $prepared): void { self::$rows[] = $prepared; }
        });

        http_fake::fake(['*' => ['body' => 'erro', 'status' => 500]]);
        (new worker('billing', $queue))->run();

        $this->assertCount(1, $queue->failed, 'o webhook com 500 falhou');
        $this->assertStringContainsString('HTTP 500', $queue->failed[0]);
        $this->assertSame('2026-0050', notifier::channel('database')::$rows[0]['data']['number']);
        http_fake::assert_sent(fn (string $method, string $url) => $url === 'https://erp.empresa.com.br/hooks/invoice');
    }

    public function test_webhook_error_status_is_a_failure_when_sent_now(): void
    {
        http_fake::fake(['*' => ['body' => 'fora', 'status' => 503]]);

        $notification = new class extends notification {
            public function via(object $notifiable): array { return ['webhook']; }
            public function to_webhook(object $notifiable): array { return ['url' => 'https://erp.empresa.com.br/x', 'payload' => ['a' => 1], 'method' => 'put']; }
        };

        notifier::send(new mt_customer('a@empresa.com.br'), $notification);

        $this->assertSame('webhook', notifier::failures()[0]['channel']);
        $this->assertStringContainsString('HTTP 503', notifier::failures()[0]['error']);
        http_fake::assert_sent(fn (string $method) => $method === 'PUT');
    }

    public function test_send_notification_job_refuses_unknown_channel(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('não entrega pela fila');

        (new send_notification_job(['channel' => 'sms', 'prepared' => []]))->handle();
    }

    public function test_worker_still_refuses_other_engine_classes(): void
    {
        $queue = new mt_memory_queue();
        queue::set_driver($queue);

        // Uma classe do motor fora da lista não roda, mesmo assinada.
        $job = new class extends job {
            public function handle(): void { throw new \LogicException('não deveria rodar'); }
        };
        $queue->push($job);

        (new worker('default', $queue))->run();

        $this->assertStringContainsString('não permitida', implode(' ', $queue->failed));
    }
}
