<?php

namespace MUCRM\Tests\http;

use MUCRM\engine\eloquent\container;
use MUCRM\engine\http\status;
use PHPUnit\Framework\TestCase;

class status_and_container_test extends TestCase
{
    public function test_status_text_covers_framework_codes(): void
    {
        $this->assertSame('Page Expired', status::text(419));
        $this->assertSame('Conflict', status::text(409));
        $this->assertSame('See Other', status::text(303));
        $this->assertSame('Client Error', status::text(499));
        $this->assertSame('Server Error', status::text(599));
    }

    public function test_send_sets_the_response_code(): void
    {
        status::send(419);

        $this->assertSame(419, http_response_code());

        status::send(42);

        $this->assertSame(419, http_response_code(), 'códigos fora de 100–599 são ignorados');

        http_response_code(200);
    }

    public function test_factory_runs_once_and_only_when_used(): void
    {
        $calls = 0;

        container::factory('lazy.test', function () use (&$calls) {
            $calls++;

            return new \stdClass();
        });

        $this->assertTrue(container::has('lazy.test'));
        $this->assertSame(0, $calls, 'registrar não cria o serviço');

        $first = container::get('lazy.test');

        $this->assertSame($first, container::get('lazy.test'));
        $this->assertSame(1, $calls);
    }

    public function test_set_replaces_a_pending_factory(): void
    {
        container::factory('lazy.replaced', static fn () => throw new \LogicException('não devia rodar'));
        container::set('lazy.replaced', 'pronto');

        $this->assertSame('pronto', container::get('lazy.replaced'));
        $this->assertSame('padrão', container::get('lazy.missing', 'padrão'));
    }
}
