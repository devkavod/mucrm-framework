<?php

namespace MUCRM\Tests\testing;

use MUCRM\engine\mail\mail;
use MUCRM\engine\queue\job;
use MUCRM\engine\support\cron;
use MUCRM\engine\testing\cache_fake;
use MUCRM\engine\testing\clock_fake;
use MUCRM\engine\testing\mail_fake;
use MUCRM\engine\testing\queue_fake;
use PHPUnit\Framework\TestCase;

/**
 * Fakes de mail, fila, cache e relógio.
 */
class fakes_test extends TestCase
{
    protected function tearDown(): void
    {
        mail_fake::clear();
        queue_fake::clear();
        cache_fake::clear();
        clock_fake::clear();
        parent::tearDown();
    }

    public function test_mail_fake_records_without_smtp(): void
    {
        mail_fake::fake();
        mail_fake::assert_nothing_sent();

        \MUCRM\engine\mail\mailer::send('ana@exemplo.com', new probe_mail('Ana'));

        mail_fake::assert_sent_count(1);
        mail_fake::assert_sent_to('ana@exemplo.com');
        mail_fake::assert_sent(fn (string $to, mail $m) => $m->subject() === 'Oi Ana');

        $this->assertCount(1, mail_fake::sent());
        $this->assertSame('ana@exemplo.com', mail_fake::sent()[0]['to']);
    }

    public function test_queue_fake_records_pushed_jobs(): void
    {
        queue_fake::fake();
        queue_fake::assert_nothing_pushed();

        probe_job::dispatch(['n' => 7]);

        queue_fake::assert_pushed_count(1);
        queue_fake::assert_pushed(probe_job::class, fn (job $j) => $j->payload() === ['n' => 7]);

        $this->assertCount(1, queue_fake::pushed());
        $this->assertSame(['n' => 7], queue_fake::pushed()[0]['job']->payload());
    }

    public function test_cache_fake_uses_memory(): void
    {
        cache_fake::fake();
        cache_fake::assert_missing('k1');

        cache()->put('k1', 'valor', 5);

        cache_fake::assert_has('k1');
        cache_fake::assert_same('k1', 'valor');

        $this->assertSame('valor', cache()->get('k1'));
    }

    public function test_clock_fake_freezes_cron_matches(): void
    {
        clock_fake::freeze('2026-12-12 15:30:00');

        $this->assertTrue(cron::matches('30 15 * * *'));
        $this->assertFalse(cron::matches('0 0 * * *'));

        clock_fake::travel(60); // 15:31
        $this->assertFalse(cron::matches('30 15 * * *'));
        $this->assertTrue(cron::matches('31 15 * * *'));
    }
}

class probe_mail extends mail
{
    public function __construct(private string $name)
    {
    }

    public function view(): string
    {
        return 'emails.probe';
    }

    public function subject(): string
    {
        return 'Oi ' . $this->name;
    }

    public function data(): array
    {
        return ['name' => $this->name];
    }

    public function render(): string
    {
        return '<p>Oi ' . $this->name . '</p>';
    }
}

class probe_job extends job
{
    public function handle(): void
    {
    }
}
