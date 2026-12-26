<?php

namespace MUCRM\Tests\http;

use MUCRM\engine\http\http;
use MUCRM\engine\http\response;
use MUCRM\engine\testing\http_fake;
use PHPUnit\Framework\TestCase;

/**
 * Timeout, retry e fake do cliente HTTP.
 */
class pending_request_test extends TestCase
{
    protected function tearDown(): void
    {
        http_fake::clear();
    }

    public function test_fake_intercepta_get_sem_rede(): void
    {
        http_fake::fake([
            'https://api.exemplo.com/users' => ['body' => ['id' => 7], 'status' => 200],
        ]);

        $response = http::get('https://api.exemplo.com/users');

        $this->assertTrue($response->successful());
        $this->assertSame(7, $response->json('id'));
        http_fake::assert_sent_count(1);
        http_fake::assert_sent(fn (string $method, string $url) => $method === 'GET' && $url === 'https://api.exemplo.com/users');
    }

    public function test_fake_grava_post_put_e_delete(): void
    {
        http_fake::fake(['*' => ['body' => '{}', 'status' => 201]]);

        http::post('https://api.exemplo.com/a', ['n' => 1]);
        http::put('https://api.exemplo.com/a/1', ['n' => 2]);
        http::delete('https://api.exemplo.com/a/1');

        http_fake::assert_sent_count(3);
        $recorded = http_fake::recorded();
        $this->assertSame('POST', $recorded[0]['method']);
        $this->assertSame(['n' => 1], $recorded[0]['data']);
        $this->assertSame('PUT', $recorded[1]['method']);
        $this->assertSame('DELETE', $recorded[2]['method']);
    }

    public function test_retry_repete_em_503_e_para_no_sucesso(): void
    {
        http_fake::fake([
            'https://api.exemplo.com/flaky' => [
                ['body' => '', 'status' => 503],
                ['body' => '{"ok":true}', 'status' => 200],
            ],
        ]);

        $response = http::retry(3, 0)->get('https://api.exemplo.com/flaky');

        $this->assertTrue($response->successful());
        $this->assertTrue($response->json('ok'));
        http_fake::assert_sent_count(2);
    }

    public function test_retry_esgota_as_tentativas_em_status_transitorio(): void
    {
        http_fake::fake([
            'https://api.exemplo.com/down' => ['body' => '', 'status' => 503],
        ]);

        $response = http::retry(3, 0)->get('https://api.exemplo.com/down');

        $this->assertSame(503, $response->status());
        http_fake::assert_sent_count(3);
    }

    public function test_fake_callable_e_assert_nothing(): void
    {
        http_fake::fake(fn () => new response('{"ping":1}', 200, ''));
        http_fake::assert_nothing_sent();

        $this->assertSame(1, http::timeout(2)->get('https://qualquer')->json('ping'));
        http_fake::assert_sent_count(1);
    }

    public function test_with_token_e_timeout_encadeiam(): void
    {
        http_fake::fake(['*' => http_fake::response(['ok' => true])]);

        $response = http::timeout(5)
            ->connect_timeout(2)
            ->with_token('abc')
            ->retry(1)
            ->post('https://api.exemplo.com/private', ['x' => 1]);

        $this->assertTrue($response->successful());
        http_fake::assert_sent(function (string $method, string $url, array $data, array $headers): bool {
            return $method === 'POST'
                && ($headers['Authorization'] ?? '') === 'Bearer abc'
                && $data === ['x' => 1];
        });
    }

    public function test_patch_e_head(): void
    {
        http_fake::fake(['*' => ['body' => '', 'status' => 204]]);

        http::patch('https://api.exemplo.com/pedidos/7', ['status' => 'pago']);
        http::head('https://cdn.exemplo.com/nota.pdf', ['v' => 2]);

        $calls = array_map(static fn (array $call): array => [$call['method'], $call['url'], $call['data']], http_fake::recorded());

        $this->assertSame([
            ['PATCH', 'https://api.exemplo.com/pedidos/7', ['status' => 'pago']],
            ['HEAD', 'https://cdn.exemplo.com/nota.pdf?v=2', []],
        ], $calls);
    }

    public function test_content_type_de_quem_chamou_e_respeitado(): void
    {
        http_fake::fake(['*' => ['body' => '', 'status' => 200]]);

        http::with_headers(['content-type' => 'application/vnd.api+json'])->post('https://api.exemplo.com/a', ['x' => 1]);
        http::with_headers(['content-type' => 'text/plain'])->with_body('<nfe/>', 'application/xml')->post('https://api.exemplo.com/b');
        http::post('https://api.exemplo.com/c', ['x' => 1]);
        http::as_form()->post('https://api.exemplo.com/d', ['x' => 1]);

        $types = array_map(
            static fn (array $call): array => array_values(array_filter($call['headers'], static fn ($name): bool => strcasecmp((string) $name, 'Content-Type') === 0, ARRAY_FILTER_USE_KEY)),
            http_fake::recorded()
        );

        $this->assertSame([['application/vnd.api+json'], ['application/xml'], ['application/json'], ['application/x-www-form-urlencoded']], $types);
    }

    public function test_dado_que_nao_vira_json_falha_sem_repetir(): void
    {
        http_fake::fake(['*' => ['body' => '', 'status' => 200]]);

        try {
            http::retry(3, 0)->post('https://api.exemplo.com/a', ['nome' => "\xB1"]);
            $this->fail('Deveria falhar em vez de mandar o corpo vazio.');
        } catch (\JsonException) {
            $this->assertSame([], http_fake::recorded());
        }
    }

    public function test_prefixo_com_metodo_no_stub(): void
    {
        http_fake::fake([
            'GET https://api.exemplo.com/only-get' => ['body' => 'get', 'status' => 200],
            'POST https://api.exemplo.com/only-get' => ['body' => 'post', 'status' => 200],
        ]);

        $this->assertSame('get', http::get('https://api.exemplo.com/only-get')->body());
        $this->assertSame('post', http::post('https://api.exemplo.com/only-get')->body());
    }
}
