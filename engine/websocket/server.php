<?php

namespace MUCRM\engine\websocket;

use MUCRM\engine\http\webhook_signature;
use MUCRM\engine\support\log;

/**
 * The WebSocket server: one process that keeps the browsers connected and hands each
 * message to the right person. Started by php mucrm websocket:serve.
 *
 * On the same port:
 *
 *   GET  (Upgrade: websocket)  a browser connecting, with the token from /_websocket
 *   POST /publish              the app sending a message, signed (websocket::send())
 *   GET  /health               is it up, and with how many connections?
 *
 * It never touches the database or the session: the token already says who the person is
 * and until when. What the browser writes is dropped, because messages only go from the
 * server to the browser.
 *
 * Limit: stream_select() follows up to PHP_FD_SETSIZE sockets per process (1024 on Linux,
 * 256 on Windows). Past the limit, new browsers get a 503 and try again later.
 */
final class server
{
    /** Close codes: the browser asks for another token and connects again. */
    public const CLOSE_RESTART = 1012;
    public const CLOSE_REFRESH = 4001;

    /** Biggest request from the app, in bytes. */
    public const MAX_PUBLISH = 262144;

    /** Sockets kept free for the app and for handshakes when the server is full. */
    private const RESERVED = 32;

    private const MAX_HEADERS = 8192;

    /** Browsers have nothing to say; this is enough to read what they send and drop it. */
    private const MAX_INPUT = 16384;

    /** A browser that does not read what it gets is disconnected past this many bytes. */
    private const MAX_OUTPUT = 1048576;

    private const REASONS = [
        200 => 'OK',
        400 => 'Bad Request',
        401 => 'Unauthorized',
        405 => 'Method Not Allowed',
        413 => 'Content Too Large',
        426 => 'Upgrade Required',
        429 => 'Too Many Requests',
        431 => 'Request Header Fields Too Large',
        503 => 'Service Unavailable',
    ];

    /** Seconds to finish the HTTP request. */
    public float $handshakeSeconds = 10;

    /** Seconds between pings: under 60, the idle limit of Nginx and Apache. */
    public float $pingSeconds = 25;

    /** Tabs (or devices) the same person may have open. */
    public int $maxPerPerson = 50;

    /** @var resource|null */
    private $listener = null;

    /** @var array<int, connection> */
    private array $connections = [];

    /** @var array<string, array<int, connection>> Open connections of each person. */
    private array $people = [];

    private int $openCount = 0;

    private bool $stopping = false;

    /** When the log last said the server is full. */
    private float $fullLoggedAt = 0.0;

    private readonly int $limit;

    /**
     * @param int      $port  0 picks a free port (tests).
     * @param int|null $limit Browsers connected at once; null (or too many) = what PHP can follow.
     */
    public function __construct(private readonly string $host, private readonly int $port, ?int $limit = null)
    {
        $most        = self::most_connections();
        $this->limit = $limit === null ? $most : max(1, min($limit, $most));
    }

    /** Browsers one process can hold. */
    public static function most_connections(): int
    {
        return (defined('PHP_FD_SETSIZE') ? (int) PHP_FD_SETSIZE : 256) - self::RESERVED;
    }

    public function limit(): int
    {
        return $this->limit;
    }

    /** Opens the port. */
    public function listen(): void
    {
        // Windows lets two processes open the same port, and only one gets the browsers.
        if (PHP_OS_FAMILY === 'Windows' && $this->port > 0 && $this->answers()) {
            throw new \RuntimeException("Não foi possível abrir {$this->host}:{$this->port}: a porta já está em uso.");
        }

        $listener = @stream_socket_server(
            "tcp://{$this->host}:{$this->port}",
            $code,
            $message,
            STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
            stream_context_create(['socket' => ['backlog' => 511]])
        );

        if ($listener === false) {
            throw new \RuntimeException("Não foi possível abrir {$this->host}:{$this->port} (a porta já está em uso?): {$message}");
        }

        stream_set_blocking($listener, false);
        $this->listener = $listener;
    }

    /** Is something already listening on this port? */
    private function answers(): bool
    {
        $host   = in_array($this->host, ['', '0.0.0.0'], true) ? '127.0.0.1' : $this->host;
        $socket = @stream_socket_client("tcp://{$host}:{$this->port}", $code, $message, 0.5);

        if ($socket === false) {
            return false;
        }

        fclose($socket);

        return true;
    }

    /** The address in use (with the real port when it was 0). */
    public function address(): string
    {
        return $this->listener === null ? '' : (string) stream_socket_get_name($this->listener, false);
    }

    /**
     * Serves until stop() is called or $shouldStop returns true. Then it says goodbye to
     * everyone, and the browsers connect again to the next process.
     *
     * @param (callable(): bool)|null $shouldStop Checked about once a second.
     */
    public function run(?callable $shouldStop = null): void
    {
        $checked = microtime(true);

        while (!$this->stopping) {
            $this->tick(1.0);

            if ($shouldStop !== null && microtime(true) - $checked >= 1) {
                $checked = microtime(true);

                if ($shouldStop()) {
                    break;
                }
            }
        }

        $this->shutdown();
    }

    public function stop(): void
    {
        $this->stopping = true;
    }

    /** Waits up to $seconds for something to happen, and takes care of it. */
    public function tick(float $seconds): void
    {
        $read  = [];
        $write = [];

        // Socket ids are never 0, so the key 0 is free for the listener.
        if ($this->listener !== null && $this->has_room()) {
            $read[0] = $this->listener;
        }

        foreach ($this->connections as $id => $connection) {
            $read[$id] = $connection->socket;

            if ($connection->output !== '') {
                $write[$id] = $connection->socket;
            }
        }

        if ($read === []) {
            return;
        }

        $except = null;
        $whole  = (int) $seconds;

        // false: a signal (SIGTERM) interrupted the wait. The pause keeps any other failure
        // from using the whole CPU.
        if (@stream_select($read, $write, $except, $whole, (int) (($seconds - $whole) * 1_000_000)) === false) {
            usleep(10_000);

            return;
        }

        if (isset($read[0])) {
            unset($read[0]);
            $this->accept();
        }

        foreach (array_keys($read) as $id) {
            $this->guard($id, $this->receive(...));
        }

        foreach (array_keys($write) as $id) {
            $this->guard($id, $this->flush(...));
        }

        $this->check_clocks(microtime(true));
    }

    /** @return array{connections: int, people: int, limit: int} */
    public function stats(): array
    {
        return ['connections' => $this->openCount, 'people' => count($this->people), 'limit' => $this->limit];
    }

    // Sockets

    /** Full: the next ones wait on the system's queue, outside PHP. */
    private function has_room(): bool
    {
        return count($this->connections) < $this->limit + self::RESERVED - 16;
    }

    private function accept(): void
    {
        for ($i = 0; $i < 64 && $this->has_room(); $i++) {
            $socket = @stream_socket_accept($this->listener, 0);

            if ($socket === false) {
                return;
            }

            stream_set_blocking($socket, false);
            stream_set_read_buffer($socket, 0);

            $id                     = (int) $socket;
            $this->connections[$id] = new connection($id, $socket, microtime(true));
        }
    }

    /** A problem in one connection closes that connection, never the server. */
    private function guard(int $id, callable $work): void
    {
        $connection = $this->connections[$id] ?? null;

        if ($connection === null) {
            return;
        }

        try {
            $work($connection);
        } catch (protocol_error $e) {
            $this->close($connection, $e->getCode(), $e->getMessage());
        } catch (\Throwable $e) {
            log::error('WebSocket: erro numa conexão: ' . $e->getMessage());
            $this->drop($connection);
        }
    }

    private function receive(connection $connection): void
    {
        $data = @fread($connection->socket, 65536);

        if ($data === false || $data === '') {
            if ($data === false || feof($connection->socket)) {
                $this->drop($connection);
            }

            return;
        }

        // Saying goodbye: it only reads to find out when the other side closed.
        if ($connection->closing) {
            return;
        }

        $connection->lastSeen = microtime(true);
        $connection->input   .= $data;

        if ($connection->open) {
            $this->read_frames($connection);
        } else {
            $this->read_request($connection);
        }
    }

    private function flush(connection $connection): void
    {
        $sent = @fwrite($connection->socket, $connection->output);

        if ($sent === false) {
            $this->drop($connection);

            return;
        }

        $connection->output = substr($connection->output, $sent);

        // All sent: stop sending and wait for the other side to close, so that nothing is
        // lost on the way.
        if ($connection->output === '' && $connection->closing && !$connection->finished) {
            $connection->finished = true;
            @stream_socket_shutdown($connection->socket, STREAM_SHUT_WR);
        }
    }

    private function send(connection $connection, string $bytes): void
    {
        if ($connection->closing) {
            return;
        }

        if (strlen($connection->output) + strlen($bytes) > self::MAX_OUTPUT) {
            $this->drop($connection);

            return;
        }

        $connection->output .= $bytes;
    }

    /** Says goodbye (close frame) and closes as soon as it is sent. */
    private function close(connection $connection, int $code, string $reason = ''): void
    {
        $this->send($connection, frame::close($code, $reason));
        $this->finish($connection);
    }

    /** Nothing else goes to this connection; it has 2 seconds to receive what is left. */
    private function finish(connection $connection): void
    {
        if ($connection->closing) {
            return;
        }

        $this->leave($connection);

        $connection->closing = true;
        $connection->closeAt = microtime(true) + 2;
        $connection->input   = '';
    }

    private function drop(connection $connection): void
    {
        $this->leave($connection);
        unset($this->connections[$connection->id]);

        if (is_resource($connection->socket)) {
            @fclose($connection->socket);
        }

        // A drop in the middle of the work: whoever still holds it sends nothing else.
        $connection->closing = true;
    }

    /** Takes the connection off the list of people. */
    private function leave(connection $connection): void
    {
        if (!$connection->open) {
            return;
        }

        $connection->open = false;
        $this->openCount--;

        foreach ($connection->addresses as $address) {
            unset($this->people[$address][$connection->id]);

            if (($this->people[$address] ?? []) === []) {
                unset($this->people[$address]);
            }
        }
    }

    /** What depends on time: slow requests, pings, dead connections and the end of the session. */
    private function check_clocks(float $now): void
    {
        foreach ($this->connections as $connection) {
            if ($connection->closing) {
                if ($now >= $connection->closeAt) {
                    $this->drop($connection);
                }
            } elseif (!$connection->open) {
                if ($now - $connection->since > $this->handshakeSeconds) {
                    $this->drop($connection);
                }
            } elseif ($now >= $connection->until) {
                $this->close($connection, self::CLOSE_REFRESH, 'refresh');
            } elseif ($now - $connection->lastSeen > $this->pingSeconds * 2.5) {
                // Two pings with no answer: the computer went to sleep or lost the network.
                $this->drop($connection);
            } elseif ($now - $connection->lastPing >= $this->pingSeconds) {
                $connection->lastPing = $now;

                // The browser answers the ping by itself and does not tell JavaScript; with the
                // empty message, the page can tell a quiet connection from a dead one.
                $this->send($connection, frame::encode('', frame::PING) . frame::encode('{}'));
            }
        }
    }

    private function shutdown(): void
    {
        if ($this->listener !== null) {
            fclose($this->listener);
            $this->listener = null;
        }

        foreach ($this->connections as $connection) {
            if ($connection->open) {
                $this->close($connection, self::CLOSE_RESTART, 'restart');
            }
        }

        $deadline = microtime(true) + 2;

        while ($this->connections !== [] && microtime(true) < $deadline) {
            $this->tick(0.1);
        }

        foreach ($this->connections as $connection) {
            $this->drop($connection);
        }
    }

    // HTTP

    private function read_request(connection $connection): void
    {
        $end = strpos($connection->input, "\r\n\r\n");

        if ($end === false) {
            if (strlen($connection->input) > self::MAX_HEADERS) {
                $this->respond($connection, 431);
            }

            return;
        }

        $lines = explode("\r\n", substr($connection->input, 0, $end));
        $first = explode(' ', array_shift($lines));

        if (count($first) !== 3 || !str_starts_with($first[2], 'HTTP/1.')) {
            $this->respond($connection, 400);

            return;
        }

        [$method, $target] = $first;
        $headers           = [];

        foreach ($lines as $line) {
            [$name, $value] = array_pad(explode(':', $line, 2), 2, '');
            $name           = strtolower(trim($name));
            $value          = trim($value);
            $headers[$name] = isset($headers[$name]) ? "{$headers[$name]}, {$value}" : $value;
        }

        $path = explode('?', $target, 2)[0];

        if ($method === 'POST' && $path === '/publish') {
            $this->read_publish($connection, $headers, $end + 4);
        } elseif ($method !== 'GET') {
            $this->respond($connection, 405);
        } elseif (strtolower($headers['upgrade'] ?? '') === 'websocket') {
            $connection->input = substr($connection->input, $end + 4);
            $this->handshake($connection, $headers);
        } elseif ($path === '/health') {
            $this->respond($connection, 200, ['status' => 'ok'] + $this->stats());
        } else {
            $this->respond($connection, 426, ['message' => 'Este endereço atende WebSocket.'], ['Upgrade: websocket']);
        }
    }

    /**
     * Turns the HTTP request into a WebSocket. The token comes as a subprotocol: the browser
     * cannot send other headers here, and in the address it would end up in the logs.
     *
     * @param array<string, string> $headers
     */
    private function handshake(connection $connection, array $headers): void
    {
        $key       = $headers['sec-websocket-key'] ?? '';
        $upgrade   = array_map('trim', explode(',', strtolower($headers['connection'] ?? '')));
        $protocols = array_map('trim', explode(',', $headers['sec-websocket-protocol'] ?? ''));

        if (!in_array('upgrade', $upgrade, true) || strlen((string) base64_decode($key, true)) !== 16) {
            $this->respond($connection, 400);

            return;
        }

        if (($headers['sec-websocket-version'] ?? '') !== '13') {
            $this->respond($connection, 426, [], ['Sec-WebSocket-Version: 13']);

            return;
        }

        $token = $protocols[0] === websocket::PROTOCOL ? token::read($protocols[1] ?? '') : null;

        if ($token === null) {
            $this->respond($connection, 401);

            return;
        }

        if ($this->openCount >= $this->limit) {
            // Once a minute: the refused browsers keep trying, and would fill the log.
            if (microtime(true) - $this->fullLoggedAt >= 60) {
                $this->fullLoggedAt = microtime(true);
                log::warning("WebSocket no limite de {$this->limit} conexões: navegadores recusados.");
            }

            $this->respond($connection, 503);

            return;
        }

        foreach ($token['to'] as $address) {
            if (count($this->people[$address] ?? []) >= $this->maxPerPerson) {
                $this->respond($connection, 429);

                return;
            }
        }

        $accept = base64_encode(sha1($key . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));

        $this->send($connection, implode("\r\n", [
            'HTTP/1.1 101 Switching Protocols',
            'Upgrade: websocket',
            'Connection: Upgrade',
            'Sec-WebSocket-Accept: ' . $accept,
            'Sec-WebSocket-Protocol: ' . websocket::PROTOCOL,
        ]) . "\r\n\r\n");

        $connection->open      = true;
        $connection->addresses = $token['to'];
        $connection->until     = $token['until'];
        $connection->lastPing  = microtime(true);
        $this->openCount++;

        foreach ($token['to'] as $address) {
            $this->people[$address][$connection->id] = $connection;
        }

        $this->read_frames($connection);
    }

    /**
     * A request from the app. The signature covers the body and the time.
     *
     *   {"action": "send", "to": ["users:15"], "message": "{...}"}   message: JSON already as text
     *   {"action": "refresh", "to": ["users:15"]}
     *
     * @param array<string, string> $headers
     * @param int                   $start   Where the body starts in the input.
     */
    private function read_publish(connection $connection, array $headers, int $start): void
    {
        $length = $headers['content-length'] ?? '';

        if (!ctype_digit($length)) {
            $this->respond($connection, 400);

            return;
        }

        $length = (int) $length;

        if ($length > self::MAX_PUBLISH) {
            $this->respond($connection, 413);

            return;
        }

        if (strlen($connection->input) < $start + $length) {
            // cURL may wait for this before sending a bigger body.
            if (strlen($connection->input) === $start && strtolower($headers['expect'] ?? '') === '100-continue') {
                $this->send($connection, "HTTP/1.1 100 Continue\r\n\r\n");
            }

            return;
        }

        $body    = substr($connection->input, $start, $length);
        $problem = webhook_signature::check(
            $body,
            $headers['x-signature'] ?? null,
            $headers['x-timestamp'] ?? null,
            websocket::publish_secrets(),
            60
        );

        if ($problem !== null) {
            $this->respond($connection, 401, ['message' => $problem]);

            return;
        }

        $data    = json_decode($body, true);
        $action  = $data['action'] ?? null;
        $targets = [];

        // By connection: someone signed in on two guards gets the message once.
        foreach (array_filter((array) ($data['to'] ?? []), 'is_string') as $address) {
            $targets += $this->people[$address] ?? [];
        }

        if ($action === 'send' && is_string($data['message'] ?? null)) {
            $frame = frame::encode($data['message']);

            foreach ($targets as $target) {
                $this->send($target, $frame);
            }
        } elseif ($action === 'refresh') {
            foreach ($targets as $target) {
                $this->close($target, self::CLOSE_REFRESH, 'refresh');
            }
        } else {
            $this->respond($connection, 400);

            return;
        }

        $this->respond($connection, 200, ['delivered' => count($targets)]);
    }

    /**
     * @param array<string, mixed> $body
     * @param list<string>         $headers
     */
    private function respond(connection $connection, int $status, array $body = [], array $headers = []): void
    {
        $json = $body === [] ? '' : (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $this->send($connection, implode("\r\n", [
            "HTTP/1.1 {$status} " . self::REASONS[$status],
            'Content-Type: application/json; charset=utf-8',
            'Content-Length: ' . strlen($json),
            'Connection: close',
            ...$headers,
        ]) . "\r\n\r\n" . $json);

        $this->finish($connection);
    }

    // WebSocket

    private function read_frames(connection $connection): void
    {
        while (!$connection->closing && ($frame = frame::take($connection->input, self::MAX_INPUT)) !== null) {
            match ($frame['opcode']) {
                frame::PING  => $this->send($connection, frame::encode($frame['content'], frame::PONG)),
                frame::PONG  => null,
                frame::CLOSE => $this->answer_close($connection, $frame['content']),
                default      => $this->read_message($connection, $frame),
            };
        }
    }

    /** The browser said goodbye: answer with the same code. */
    private function answer_close(connection $connection, string $content): void
    {
        if ($content === '') {
            $this->close($connection, 1000);

            return;
        }

        $code  = strlen($content) >= 2 ? unpack('n', $content)[1] : 0;
        $known = $code >= 1000 && $code <= 1014 && !in_array($code, [1004, 1005, 1006], true);

        if ((!$known && ($code < 3000 || $code > 4999)) || preg_match('//u', substr($content, 2)) !== 1) {
            throw new protocol_error('invalid close', 1002);
        }

        $this->close($connection, $code);
    }

    /**
     * A message from the browser: checked as the RFC asks, and dropped.
     *
     * @param array{final: bool, opcode: int, content: string} $frame
     */
    private function read_message(connection $connection, array $frame): void
    {
        $continues = $frame['opcode'] === frame::CONTINUATION;

        if ($continues !== ($connection->partialOpcode !== null)) {
            throw new protocol_error('frames out of order', 1002);
        }

        $connection->partialOpcode ??= $frame['opcode'];
        $connection->partial .= $frame['content'];

        if (strlen($connection->partial) > self::MAX_INPUT) {
            throw new protocol_error('message too big', 1009);
        }

        if (!$frame['final']) {
            return;
        }

        if ($connection->partialOpcode === frame::TEXT && preg_match('//u', $connection->partial) !== 1) {
            throw new protocol_error('text is not UTF-8', 1007);
        }

        $connection->partial       = '';
        $connection->partialOpcode = null;
    }
}
