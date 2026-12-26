<?php

namespace MUCRM\Tests\notification;

use MUCRM\engine\mail\mail;
use MUCRM\engine\notification\channel;
use MUCRM\engine\notification\notifiable;
use MUCRM\engine\notification\notification;
use MUCRM\engine\notification\notifier;
use MUCRM\engine\testing\http_fake;
use MUCRM\engine\testing\mail_fake;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Notificação com canais: mail + webhook; falha isolada por canal.
 */
class notifier_test extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        notifier::flush_for_test();
        mail_fake::clear();
        http_fake::clear();
    }

    protected function tearDown(): void
    {
        notifier::flush_for_test();
        mail_fake::clear();
        http_fake::clear();
        parent::tearDown();
    }

    public function test_sends_mail_and_webhook_without_app_knowing_smtp(): void
    {
        mail_fake::fake();
        http_fake::fake(['*' => ['body' => 'ok', 'status' => 200]]);

        $user = new probe_user('ana@exemplo.com');
        $user->notify(new probe_notification());

        mail_fake::assert_sent_to('ana@exemplo.com');
        http_fake::assert_sent_count(1);
        http_fake::assert_sent(fn (string $m, string $url) => $m === 'POST' && $url === 'https://hooks.exemplo.com/shipped');
        $this->assertSame([], notifier::failures());
        $this->assertCount(1, mail_fake::sent());
    }

    public function test_queue_that_refuses_the_notification_is_a_failure_of_the_channel(): void
    {
        \MUCRM\engine\queue\queue::set_driver(new class implements \MUCRM\engine\queue\queue_driver {
            public function push(\MUCRM\engine\queue\job $job, int $delay = 0): bool
            {
                return false;
            }

            public function reserve(?string $queueName): ?object
            {
                return null;
            }

            public function delete(object $jobRow): void
            {
            }

            public function release(object $jobRow, int $delaySeconds, string $error): void
            {
            }

            public function fail(object $jobRow, string $error): bool
            {
                return false;
            }
        });

        try {
            $notification        = new probe_notification();
            $notification->queue = true;
            (new probe_user('ana@exemplo.com'))->notify($notification);

            $this->assertSame(['mail', 'webhook'], array_column(notifier::failures(), 'channel'));
            $this->assertStringContainsString('A fila recusou', notifier::failures()[0]['error']);
        } finally {
            \MUCRM\engine\queue\queue::set_driver(null);
        }
    }

    public function test_channel_failure_does_not_stop_others(): void
    {
        mail_fake::fake();
        http_fake::clear(); // webhook vai falhar sem fake/rede

        notifier::extend('webhook', new class implements channel {
            public function send(object $notifiable, notification $notification): void
            {
                throw new RuntimeException('webhook fora');
            }
        });

        $user = new probe_user('ana@exemplo.com');
        notifier::send($user, new probe_notification());

        mail_fake::assert_sent_count(1);
        $this->assertCount(1, notifier::failures());
        $this->assertSame('webhook', notifier::failures()[0]['channel']);
    }

    public function test_custom_database_channel_receives_payload(): void
    {
        $rows = [];

        notifier::extend('database', new class ($rows) implements channel {
            /** @param list<array<string, mixed>> $rows */
            public function __construct(private array &$rows)
            {
            }

            public function send(object $notifiable, notification $notification): void
            {
                $this->rows[] = $notification->to_array($notifiable);
            }
        });

        $user = new probe_user('a@b.com');
        $user->id = 9;

        notifier::send($user, new class extends notification {
            public function via(object $notifiable): array
            {
                return ['database'];
            }

            public function to_array(object $notifiable): array
            {
                return ['hello' => 'world', 'uid' => $notifiable->id ?? null];
            }
        });

        $this->assertSame([['hello' => 'world', 'uid' => 9]], $rows);
    }
}

class probe_user
{
    use notifiable;

    public function __construct(public string $email, public int $id = 1)
    {
    }
}

class probe_notification extends notification
{
    public function via(object $notifiable): array
    {
        return ['mail', 'webhook'];
    }

    public function to_mail(object $notifiable): mail
    {
        return new class extends mail {
            public function view(): string
            {
                return 'emails.probe';
            }

            public function subject(): string
            {
                return 'Pedido enviado';
            }

            public function data(): array
            {
                return [];
            }

            public function render(): string
            {
                return '<p>ok</p>';
            }
        };
    }

    public function to_webhook(object $notifiable): array
    {
        return [
            'url'     => 'https://hooks.exemplo.com/shipped',
            'payload' => ['user' => $notifiable->email ?? ''],
        ];
    }
}
