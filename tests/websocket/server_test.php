<?php

namespace MUCRM\Tests\websocket;

use MUCRM\engine\core\config;
use MUCRM\engine\http\webhook_signature;
use MUCRM\engine\websocket\frame;
use MUCRM\engine\websocket\server;
use MUCRM\engine\websocket\token;
use MUCRM\engine\websocket\websocket;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/browser_socket.php';

/**
 * O servidor com sockets de verdade, no mesmo processo do teste: a cada espera, o teste
 * roda um tick(). Assim dá para mandar qualquer byte e encurtar os tempos.
 */
class server_test extends TestCase
{
    private server $server;

    /** @var list<browser_socket> */
    private array $sockets = [];

    /** @var array<string, mixed> */
    private array $saved = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['system.app_key', 'system.previous_keys'] as $key) {
            $this->saved[$key] = config::get($key);
        }

        config::set('system.app_key', 'chave-do-teste-de-servidor-websocket-0123456789');
        config::set('system.previous_keys', null);

        $this->start();
    }

    protected function tearDown(): void
    {
        foreach ($this->sockets as $socket) {
            $socket->close();
        }

        $this->server->stop();
        $this->server->run();

        foreach ($this->saved as $key => $value) {
            config::set($key, $value);
        }

        parent::tearDown();
    }

    private function start(?int $limit = null): void
    {
        $this->server = new server('127.0.0.1', 0, $limit);
        $this->server->listen();
    }

    private function socket(): browser_socket
    {
        return $this->sockets[] = new browser_socket($this->server->address(), fn () => $this->server->tick(0.005));
    }

    private function token(string ...$addresses): string
    {
        return token::issue($addresses, time() + 900);
    }

    private function connect(string ...$addresses): browser_socket
    {
        $socket = $this->socket();
        $this->assertStringStartsWith('HTTP/1.1 101 ', $socket->open($this->token(...$addresses)));

        return $socket;
    }

    /** Pedido do app, assinado; $headers troca o que for preciso. */
    private function publish(array $request, array $headers = [], ?string $body = null): string
    {
        $signed = json_encode($request, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $body ??= $signed;

        $socket = $this->socket();
        $socket->write(browser_socket::request('POST /publish HTTP/1.1', $headers + [
            'Host'           => $this->server->address(),
            'Content-Length' => (string) strlen($body),
        ] + webhook_signature::headers($signed, websocket::publish_secrets()[0]), $body));

        return $socket->response();
    }

    private function send(array $to, string $event, array $data = []): string
    {
        return $this->publish(['action' => 'send', 'to' => $to, 'message' => json_encode(['event' => $event, 'data' => $data])]);
    }

    private function pump(float $seconds): void
    {
        $deadline = microtime(true) + $seconds;

        while (microtime(true) < $deadline) {
            $this->server->tick(0.005);
        }
    }

    // ─── Conexão ─────────────────────────────────────────────────────────────

    public function test_handshake_of_the_rfc(): void
    {
        $headers = $this->socket()->open($this->token('users:15'));

        $this->assertStringStartsWith('HTTP/1.1 101 Switching Protocols', $headers);
        // O exemplo da seção 1.3: esta chave dá este Accept.
        $this->assertStringContainsString('Sec-WebSocket-Accept: s3pPLMBiTxaQ9kYGzzhZRbK+xOo=', $headers);
        $this->assertStringContainsString('Upgrade: websocket', $headers);
        // O navegador só aceita um dos subprotocolos que ofereceu, e o token não volta.
        $this->assertMatchesRegularExpression('/^Sec-WebSocket-Protocol: mucrm\r?$/m', $headers);
        $this->assertSame(['connections' => 1, 'people' => 1, 'limit' => $this->server->limit()], $this->server->stats());
    }

    public function test_without_a_valid_token_nobody_connects(): void
    {
        $now    = time();
        $tokens = [
            'inventado'  => 'abc.def',
            'vazio'      => '',
            'vencido'    => token::issue(['users:15'], $now + 900, $now - 120),
            'sessão fim' => token::issue(['users:15'], $now - 1),
            'adulterado' => 'A' . $this->token('users:15'),
        ];

        foreach ($tokens as $case => $token) {
            $socket = $this->socket();
            $socket->write(browser_socket::upgrade($token));
            $this->assertSame(401, $socket->status(), $case);
        }

        // Sem o subprotocolo, e com outro.
        foreach ([null, 'chat', $this->token('users:15')] as $protocol) {
            $socket = $this->socket();
            $socket->write(browser_socket::upgrade('', ['Sec-WebSocket-Protocol' => $protocol]));
            $this->assertSame(401, $socket->status());
        }

        $this->assertSame(0, $this->server->stats()['connections']);
    }

    #[DataProvider('bad_requests')]
    public function test_bad_requests_get_an_http_answer(string $request, int $status): void
    {
        $socket = $this->socket();
        $socket->write($request);

        $this->assertSame($status, $socket->status());
    }

    /** @return array<string, array{string, int}> */
    public static function bad_requests(): array
    {
        return [
            'página aberta no navegador' => ["GET / HTTP/1.1\r\nHost: x\r\n\r\n", 426],
            'não é HTTP'                 => ["qualquer coisa\r\n\r\n", 400],
            'linha vazia'                => ["\r\n\r\n", 400],
            'HTTP/2'                     => ["PRI * HTTP/2.0\r\n\r\n", 400],
            'DELETE'                     => ["DELETE /ws HTTP/1.1\r\nHost: x\r\n\r\n", 405],
            'POST noutro lugar'          => ["POST /ws HTTP/1.1\r\nHost: x\r\nContent-Length: 0\r\n\r\n", 405],
            'cabeçalhos sem fim'         => ["GET /ws HTTP/1.1\r\nX-Grande: " . str_repeat('a', 9000), 431],
            'versão antiga'              => [browser_socket::upgrade('x', ['Sec-WebSocket-Version' => '8']), 426],
            'sem chave'                  => [browser_socket::upgrade('x', ['Sec-WebSocket-Key' => null]), 400],
            'chave curta'                => [browser_socket::upgrade('x', ['Sec-WebSocket-Key' => 'YWJj']), 400],
            'sem Connection: Upgrade'    => [browser_socket::upgrade('x', ['Connection' => 'keep-alive']), 400],
        ];
    }

    public function test_request_arriving_byte_by_byte(): void
    {
        $socket = $this->socket();

        foreach (str_split(browser_socket::upgrade($this->token('users:15'))) as $byte) {
            $socket->write($byte);
        }

        $this->assertTrue($socket->wait(static fn (string $received): bool => str_contains($received, "\r\n\r\n")));
        $this->assertStringStartsWith('HTTP/1.1 101 ', $socket->received);
    }

    public function test_slow_request_is_dropped(): void
    {
        $this->server->handshakeSeconds = 0.2;

        $socket = $this->socket();
        $socket->write("GET /ws HTTP/1.1\r\n");

        $this->assertTrue($socket->closed(3));
    }

    public function test_health(): void
    {
        $this->connect('users:15');
        $socket = $this->socket();
        $socket->write("GET /health HTTP/1.1\r\nHost: x\r\n\r\n");

        $body = json_decode(explode("\r\n\r\n", $socket->response(), 2)[1], true);
        $this->assertSame(['status' => 'ok', 'connections' => 1, 'people' => 1, 'limit' => $this->server->limit()], $body);
    }

    // ─── Mensagens ───────────────────────────────────────────────────────────

    public function test_message_reaches_every_tab_of_the_person_and_nobody_else(): void
    {
        $office = $this->connect('users:15');
        $phone  = $this->connect('users:15');
        $other  = $this->connect('users:16');

        $this->assertStringContainsString('{"delivered":2}', $this->send(['users:15'], 'notification', ['message' => 'Fatura 1042 paga — ação concluída']));

        $expected = ['event' => 'notification', 'data' => ['message' => 'Fatura 1042 paga — ação concluída']];
        $this->assertSame($expected, $office->message());
        $this->assertSame($expected, $phone->message());
        $this->assertNull($other->message(0.2));

        // Uma lista de pessoas; ninguém conectado é zero, e não erro.
        $this->assertStringContainsString('{"delivered":3}', $this->send(['users:15', 'users:16', 'users:99'], 'aviso'));
        $this->assertStringContainsString('{"delivered":0}', $this->send(['users:99'], 'aviso'));
        $this->assertSame('aviso', $other->message()['event']);
    }

    public function test_browser_signed_in_twice_gets_the_message_once(): void
    {
        $socket = $this->connect('users:15', 'admins:2');

        $this->assertStringContainsString('{"delivered":1}', $this->send(['users:15', 'admins:2'], 'aviso'));
        $this->assertSame('aviso', $socket->message()['event']);
        $this->assertNull($socket->message(0.2));

        $this->assertStringContainsString('{"delivered":1}', $this->send(['admins:2'], 'so-admin'));
        $this->assertSame('so-admin', $socket->message()['event']);
    }

    public function test_messages_keep_their_order_and_size(): void
    {
        $socket = $this->connect('users:15');

        foreach ([1, 130, 60000] as $size) {
            $this->send(['users:15'], 'tamanho', ['texto' => str_repeat('a', $size)]);
        }

        foreach ([1, 130, 60000] as $size) {
            $this->assertSame($size, strlen($socket->message()['data']['texto']));
        }
    }

    public function test_only_the_app_publishes(): void
    {
        $socket  = $this->connect('users:15');
        $request = ['action' => 'send', 'to' => ['users:15'], 'message' => '{"event":"x","data":{}}'];

        // Sem assinatura, com a de outro sistema, com o corpo trocado e fora do tempo.
        $this->assertStringStartsWith('HTTP/1.1 401 ', $this->publish($request, ['X-Signature' => null, 'X-Timestamp' => null]));
        $this->assertStringStartsWith('HTTP/1.1 401 ', $this->publish($request, webhook_signature::headers(json_encode($request), 'outro segredo')));
        $this->assertStringStartsWith('HTTP/1.1 401 ', $this->publish($request, [], json_encode(['to' => ['admins:1']] + $request)));

        $old  = time() - 90;
        $body = json_encode($request, JSON_UNESCAPED_SLASHES);
        $this->assertStringStartsWith('HTTP/1.1 401 ', $this->publish($request, [
            'X-Timestamp' => (string) $old,
            'X-Signature' => webhook_signature::sign($body, websocket::publish_secrets()[0], $old),
        ]));

        // O token do navegador não serve para publicar.
        $this->assertStringStartsWith('HTTP/1.1 401 ', $this->publish($request, webhook_signature::headers($body, $this->token('users:15'))));

        $this->assertNull($socket->message(0.2), 'nada foi entregue');
        $this->assertStringStartsWith('HTTP/1.1 200 ', $this->publish($request));
    }

    public function test_bad_publish_requests(): void
    {
        $this->assertStringStartsWith('HTTP/1.1 400 ', $this->publish(['action' => 'apagar', 'to' => ['users:15']]));
        $this->assertStringStartsWith('HTTP/1.1 400 ', $this->publish(['action' => 'send', 'to' => ['users:15']]));
        $this->assertStringStartsWith('HTTP/1.1 400 ', $this->publish(['action' => 'send', 'to' => ['users:15'], 'message' => ['x']]));
        $this->assertStringStartsWith('HTTP/1.1 400 ', $this->publish([], ['Content-Length' => null]));
        $this->assertStringStartsWith('HTTP/1.1 400 ', $this->publish([], ['Content-Length' => '-5']));
        $this->assertStringStartsWith('HTTP/1.1 413 ', $this->publish([], ['Content-Length' => (string) (server::MAX_PUBLISH + 1)], ''));
    }

    public function test_curl_waiting_for_100_continue(): void
    {
        $browser = $this->connect('users:15');
        $body    = json_encode(['action' => 'send', 'to' => ['users:15'], 'message' => '{"event":"grande","data":{}}']);
        $socket  = $this->socket();

        $socket->write(browser_socket::request('POST /publish HTTP/1.1', [
            'Expect'         => '100-continue',
            'Content-Length' => (string) strlen($body),
        ] + webhook_signature::headers($body, websocket::publish_secrets()[0])));

        $this->assertTrue($socket->wait(static fn (string $received): bool => str_starts_with($received, "HTTP/1.1 100 Continue\r\n\r\n")));
        $socket->write($body);
        $this->assertStringContainsString('HTTP/1.1 200 OK', $socket->response());
        $this->assertSame('grande', $browser->message()['event']);
    }

    // ─── O que o navegador manda ─────────────────────────────────────────────

    public function test_ping_gets_a_pong_and_messages_are_dropped(): void
    {
        $socket = $this->connect('users:15');

        $socket->write(browser_socket::frame('oi', 0x89));
        $this->assertSame([frame::PONG, 'oi'], $socket->next());

        // Texto, binário e uma mensagem em três pedaços com um ping no meio.
        $socket->write(browser_socket::frame('olá') . browser_socket::frame("\xff\x00", 0x82));
        $socket->write(browser_socket::frame('a', 0x01) . browser_socket::frame('b', 0x00) . browser_socket::frame('meio', 0x89) . browser_socket::frame('c', 0x80));
        $this->assertSame([frame::PONG, 'meio'], $socket->next());

        // Continua de pé.
        $this->send(['users:15'], 'aviso');
        $this->assertSame('aviso', $socket->message()['event']);
    }

    #[DataProvider('violations')]
    public function test_broken_browser_is_disconnected_with_the_right_code(string $bytes, int $code): void
    {
        $healthy = $this->connect('users:16');
        $socket  = $this->connect('users:15');
        $socket->write($bytes);

        $this->assertSame($code, $socket->close_code());
        $this->assertTrue($socket->closed());
        $this->assertSame(1, $this->server->stats()['connections'], 'só a conexão quebrada cai');

        $this->send(['users:16'], 'aviso');
        $this->assertSame('aviso', $healthy->message()['event']);
    }

    /** @return array<string, array{string, int}> */
    public static function violations(): array
    {
        return [
            'sem máscara'               => ["\x81\x02oi", 1002],
            'continuação sem começo'    => [browser_socket::frame('x', 0x80), 1002],
            'outra mensagem no meio'    => [browser_socket::frame('a', 0x01) . browser_socket::frame('b', 0x81), 1002],
            'texto que não é UTF-8'     => [browser_socket::frame("\xc3\x28"), 1007],
            'frame grande demais'       => [browser_socket::frame(str_repeat('a', 20000)), 1009],
            'grande demais em pedaços'  => [browser_socket::frame(str_repeat('a', 10000), 0x01) . browser_socket::frame(str_repeat('a', 10000), 0x00), 1009],
            'fechamento com código ruim' => [browser_socket::frame(pack('n', 1005), 0x88), 1002],
            'fechamento com 1 byte'     => [browser_socket::frame('x', 0x88), 1002],
            'motivo que não é UTF-8'    => [browser_socket::frame(pack('n', 1000) . "\xff", 0x88), 1002],
        ];
    }

    public function test_browser_saying_goodbye(): void
    {
        $socket = $this->connect('users:15');
        $socket->write(browser_socket::frame(pack('n', 1001) . 'saindo', 0x88));
        $this->assertSame(1001, $socket->close_code());
        $this->assertTrue($socket->closed());

        // Sem código.
        $socket = $this->connect('users:15');
        $socket->write(browser_socket::frame('', 0x88));
        $this->assertSame(1000, $socket->close_code());

        // Aba que sumiu sem avisar.
        $socket = $this->connect('users:15');
        $socket->close();
        $this->pump(0.2);

        $this->assertSame(['connections' => 0, 'people' => 0], array_diff_key($this->server->stats(), ['limit' => 0]));
    }

    // ─── Tempo ───────────────────────────────────────────────────────────────

    public function test_heartbeat_and_dead_connections(): void
    {
        $this->server->pingSeconds = 0.2;

        $alive = $this->connect('users:15');
        $dead  = $this->connect('users:16');

        // O vivo responde ao ping; o outro (notebook fechado) não responde nada.
        for ($i = 0; $i < 4; $i++) {
            $this->assertSame([frame::PING, ''], $alive->next());
            $this->assertSame([frame::TEXT, '{}'], $alive->next());
            $alive->write(browser_socket::frame('', 0x8A));
        }

        $this->assertTrue($dead->closed(1));
        $this->assertSame(1, $this->server->stats()['connections']);
    }

    public function test_connection_ends_with_the_session(): void
    {
        $socket = $this->socket();
        $socket->open(token::issue(['users:15'], time() + 2));

        $this->assertSame(server::CLOSE_REFRESH, $socket->close_code(4));
        $this->assertSame(0, $this->server->stats()['connections']);
    }

    public function test_refresh_closes_every_tab_of_the_person(): void
    {
        $office = $this->connect('users:15');
        $phone  = $this->connect('users:15');
        $other  = $this->connect('users:16');

        $this->assertStringContainsString('{"delivered":2}', $this->publish(['action' => 'refresh', 'to' => ['users:15']]));
        $this->assertSame(server::CLOSE_REFRESH, $office->close_code());
        $this->assertSame(server::CLOSE_REFRESH, $phone->close_code());
        $this->assertSame(1, $this->server->stats()['connections']);

        $this->send(['users:15', 'users:16'], 'aviso');
        $this->assertSame('aviso', $other->message()['event']);
    }

    public function test_stopping_says_goodbye_and_frees_the_port(): void
    {
        $address = $this->server->address();
        $socket  = $this->connect('users:15');
        $half    = $this->socket();
        $half->write("GET /ws HTTP/1.1\r\n");

        $started = microtime(true);
        $this->server->run(static fn (): bool => true);

        $this->assertLessThan(4, microtime(true) - $started);
        $this->assertSame(server::CLOSE_RESTART, $socket->close_code(1));
        $this->assertFalse(@stream_socket_client("tcp://{$address}", $code, $message, 1));
    }

    // ─── Limites ─────────────────────────────────────────────────────────────

    public function test_full_server_refuses_browsers_and_still_takes_the_app(): void
    {
        $this->start(limit: 3);

        $sockets = [$this->connect('users:1'), $this->connect('users:2'), $this->connect('users:3')];

        $extra = $this->socket();
        $extra->write(browser_socket::upgrade($this->token('users:4')));
        $this->assertSame(503, $extra->status());

        $this->assertStringContainsString('{"delivered":3}', $this->send(['users:1', 'users:2', 'users:3'], 'aviso'));

        // Uma vaga abre, outro entra.
        $sockets[0]->close();
        $this->pump(0.1);
        $this->connect('users:4');
    }

    public function test_one_person_does_not_take_every_place(): void
    {
        $this->server->maxPerPerson = 2;

        $this->connect('users:15');
        $this->connect('users:15');

        $extra = $this->socket();
        $extra->write(browser_socket::upgrade($this->token('users:15')));
        $this->assertSame(429, $extra->status());

        $this->connect('users:16');
    }

    public function test_limit_never_passes_what_php_can_follow(): void
    {
        $most = server::most_connections();

        $this->assertGreaterThan(200, $most);
        $this->assertSame($most, (new server('127.0.0.1', 0))->limit());
        $this->assertSame($most, (new server('127.0.0.1', 0, 999999))->limit());
        $this->assertSame(10, (new server('127.0.0.1', 0, 10))->limit());
    }

    public function test_browser_that_does_not_read_is_disconnected(): void
    {
        $stuck = $this->connect('users:15');
        $other = $this->connect('users:16');

        // Ninguém lê o socket: enche o buffer do sistema e depois o do servidor.
        for ($i = 0; $i < 400 && $this->server->stats()['connections'] === 2; $i++) {
            $this->send(['users:15'], 'aviso', ['texto' => str_repeat('a', 60000)]);
        }

        $this->assertSame(1, $this->server->stats()['connections'], 'o travado caiu');

        $this->send(['users:16'], 'aviso');
        $this->assertSame('aviso', $other->message()['event']);
        $stuck->close();
    }

    public function test_silent_sockets_do_not_keep_the_others_out(): void
    {
        $this->start(limit: 3);
        $ana = $this->connect('users:15');

        // Conectam e não dizem nada: mais do que cabe no servidor.
        for ($i = 0; $i < 40; $i++) {
            $this->socket();
        }

        $this->pump(0.1);
        $start = microtime(true);

        $this->assertStringContainsString('{"delivered":1}', $this->send(['users:15'], 'aviso'));
        $this->assertSame('aviso', $ana->message()['event']);
        $this->connect('users:16');
        $this->assertLessThan(3, microtime(true) - $start, 'sem esperar o prazo dos calados');

        // Quem já está conectado nunca perde o lugar.
        $this->assertSame(2, $this->server->stats()['connections']);
    }

    public function test_memory_has_a_ceiling_for_the_whole_server(): void
    {
        $stuck = [$this->connect('users:15'), $this->connect('users:15'), $this->connect('users:15')];
        $other = $this->connect('users:16');

        // Cada travado ainda está dentro do limite dele; a soma é que passa.
        $this->server->memoryBudget = memory_get_usage() + 1_200_000;

        for ($i = 0; $i < 300 && $this->server->stats()['connections'] === 4; $i++) {
            $this->send(['users:15'], 'aviso', ['texto' => str_repeat('a', 60000)]);
            $this->assertLessThan($this->server->memoryBudget + 700_000, memory_get_usage());
        }

        $connections = $this->server->stats()['connections'];
        $this->assertLessThan(4, $connections, 'um travado caiu');
        $this->assertGreaterThan(1, $connections, 'só caiu o necessário');

        $this->send(['users:16'], 'aviso');
        $this->assertSame('aviso', $other->message()['event']);
        $this->assertCount(3, $stuck);
    }

    public function test_unsigned_publish_is_refused_before_its_body_arrives(): void
    {
        foreach ([
            'missing' => ['X-Signature' => null, 'X-Timestamp' => (string) time()],
            'expired' => ['X-Signature' => 'sha256=abc', 'X-Timestamp' => (string) (time() - 61)],
        ] as $reason => $headers) {
            $socket = $this->socket();
            $socket->write(browser_socket::request('POST /publish HTTP/1.1', ['Content-Length' => '200000'] + $headers));
            $answer = $socket->response();

            $this->assertStringStartsWith('HTTP/1.1 401 ', $answer);
            $this->assertStringContainsString($reason, $answer);
        }
    }

    public function test_browser_that_never_stops_sending_is_disconnected(): void
    {
        $flood = $this->connect('users:15');
        $calm  = $this->connect('users:16');

        $calm->write(str_repeat(browser_socket::frame('oi'), 50));
        $flood->write(str_repeat(browser_socket::frame('oi'), 101));

        $this->assertSame(1008, $flood->close_code());
        $this->pump(0.1);
        $this->assertSame(1, $this->server->stats()['connections']);
    }

    public function test_allowed_origins(): void
    {
        $status = function (?string $origin): int {
            $socket = $this->socket();
            $socket->write(browser_socket::upgrade($this->token('users:15'), ['Origin' => $origin]));
            $socket->wait(static fn (string $received): bool => str_contains($received, "\r\n\r\n"));

            return (int) substr($socket->received, 9, 3);
        };

        // Sem configurar, tudo como antes: qualquer site com um token válido.
        $this->assertSame(101, $status('https://outro.com'));

        $this->server->allowedOrigins = ['https://portal.empresa.com.br', 'https://*.loja.com.br'];

        $this->assertSame(101, $status('https://portal.empresa.com.br'));
        $this->assertSame(101, $status('https://sul.loja.com.br'));
        $this->assertSame(101, $status(null), 'aplicativo de celular não manda Origin');
        $this->assertSame(403, $status('https://outro.com'));
    }

    public function test_same_id_on_two_guards_is_two_people(): void
    {
        $customer = $this->connect('users:15');
        $admin    = $this->connect('admins:15');

        $this->assertStringContainsString('{"delivered":1}', $this->send(['admins:15'], 'pedido.novo'));
        $this->assertSame('pedido.novo', $admin->message()['event']);
        $this->assertNull($customer->message(0.2));
    }

    public function test_closed_connections_leave_nothing_behind(): void
    {
        $lists  = [new \ReflectionProperty(server::class, 'connections'), new \ReflectionProperty(server::class, 'people')];
        $before = 0;

        for ($round = 0; $round < 6; $round++) {
            for ($i = 0; $i < 20; $i++) {
                $socket = $this->connect("users:{$i}");
                $this->send(["users:{$i}"], 'aviso', ['texto' => str_repeat('a', 20000)]);
                $socket->close();
            }

            $this->sockets = [];
            $this->pump(0.1);
            gc_collect_cycles();

            foreach ($lists as $list) {
                $this->assertSame([], $list->getValue($this->server));
            }

            // A primeira rodada carrega classes; depois dela a memória não cresce.
            $before = $round === 1 ? memory_get_usage() : $before;
        }

        $this->assertLessThan(100_000, memory_get_usage() - $before);
    }

    public function test_ipv6_address(): void
    {
        $server = new server('::1', 0);

        try {
            $server->listen();
        } catch (\RuntimeException) {
            $this->markTestSkipped('Máquina sem IPv6.');
        }

        $this->assertStringStartsWith('[::1]:', $server->address());
        $server->stop();
        $server->run();

        $this->assertSame(['127.0.0.1', '[::1]', '[::1]', '10.0.0.5'], array_map(server::reachable(...), ['0.0.0.0', '::', '::1', '10.0.0.5']));
    }

    public function test_port_in_use_is_a_clear_error(): void
    {
        $port = (int) substr((string) strrchr($this->server->address(), ':'), 1);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Não foi possível abrir 127.0.0.1:{$port}");

        (new server('127.0.0.1', $port))->listen();
    }
}
