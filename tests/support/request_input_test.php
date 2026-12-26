<?php

namespace MUCRM\Tests\support;

use MUCRM\engine\core\kernel;
use MUCRM\engine\eloquent\container;
use MUCRM\engine\http\{headers, response_finished};
use MUCRM\engine\router\router;
use MUCRM\engine\support\request;
use PHPUnit\Framework\TestCase;

/**
 * O que chega na requisição (JSON, formulário em PUT), only()/except() e o que sai em JSON.
 */
class request_input_test extends TestCase
{
    private array $server = [];

    protected function setUp(): void
    {
        $this->server = $_SERVER;
        $_GET         = $_POST = [];
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
        $_GET    = $_POST = [];
        request::forget_current();
        container::set('router', null);
    }

    private function request(string $method, string $type, string $body): request
    {
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['CONTENT_TYPE']   = $type;
        request::forget_current($body);

        return request::current();
    }

    public function test_json_that_is_not_an_object_is_an_empty_input(): void
    {
        $_GET = ['page' => '2'];

        foreach (['null', '"texto"', '5', 'true', '{quebrado', ''] as $body) {
            $this->assertSame(['page' => '2'], $this->request('POST', 'application/json', $body)->all(), $body);
        }

        $this->assertSame(['page' => '2', 'name' => 'Ana'], $this->request('POST', 'application/json', '{"name":"Ana"}')->all());
    }

    public function test_form_sent_with_put_is_read(): void
    {
        $type = 'application/x-www-form-urlencoded; charset=UTF-8';

        foreach (['PUT', 'PATCH', 'DELETE'] as $method) {
            $this->assertSame(['name' => 'Ana', 'tags' => ['a', 'b']], $this->request($method, $type, 'name=Ana&tags[]=a&tags[]=b')->all());
        }

        // _method=PUT num POST: os campos já estão no $_POST.
        $_POST = ['name' => 'Bia'];
        $this->assertSame(['name' => 'Bia'], $this->request('POST', $type, 'name=Outra')->all());
    }

    public function test_only_and_except(): void
    {
        $request = $this->request('POST', 'application/json', '{"name":" Ana ","address":{"city":"Recife","zip":"50000"},"role":"admin","note":null}');

        $this->assertSame(['name' => 'Ana', 'note' => null], $request->only(['name', 'note', 'missing']));
        $this->assertSame(['address' => ['city' => 'Recife']], $request->only(['address.city']));
        $this->assertSame(['address' => ['city' => 'Recife'], 'note' => null], $request->except(['name', 'role', 'address.zip', 'missing']));
    }

    public function test_json_helper_accepts_anything_and_extra_headers(): void
    {
        $this->assertSame(['true', 200], array_slice($this->json_response(static fn () => json(true)), 0, 2));

        [$body, $status, $headers] = $this->json_response(static fn () => json(['id' => 7], 201, ['Location' => '/pedidos/7']));
        $this->assertSame(['{"id":7}', 201], [$body, $status]);
        $this->assertContains('Location: /pedidos/7', $headers);
    }

    public function test_invalid_text_does_not_empty_the_json(): void
    {
        $this->assertSame('{"name":"\ufffdlvaro"}', $this->json_response(static fn () => json(['name' => "\xC1lvaro"]))[0]);
    }

    public function test_value_that_cannot_become_json_is_an_error_and_not_an_empty_200(): void
    {
        $this->expectException(\JsonException::class);

        $this->json_response(static fn () => json(['value' => NAN]));
    }

    public function test_redirect_keeps_the_status_that_was_set(): void
    {
        container::set('router', new router('http://127.0.0.1'));

        foreach ([[301, 301], [303, 303], [200, 302], [422, 302]] as [$status, $expected]) {
            [, $sent, $headers] = $this->json_response(static fn () => res()->status($status)->to('/novo'));

            $this->assertSame($expected, $sent);
            $this->assertStringStartsWith('Location: ', $headers[0]);
        }
    }

    /** @return array{string, int, list<string>} */
    private function json_response(callable $send): array
    {
        headers::capture();
        ob_start();
        kernel::in_process(true, ob_get_level());

        try {
            $send();
        } catch (response_finished) {
        } finally {
            $response = [(string) ob_get_clean(), headers::status_code(), headers::all()];
            kernel::in_process(false);
            headers::release();
        }

        return $response;
    }
}
