<?php

namespace MUCRM\engine\websocket;

use MUCRM\engine\http\cors;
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
 * Limit: PHP's stream_select() watches up to PHP_FD_SETSIZE connections per process (1024 on Linux,
 * 256 on Windows). Past the limit, new browsers get a 503 and try again later.
 */
final class server
{
    /** Close codes: the browser asks for another token and connects again. */
    public const CLOSE_RESTART = 1012;
    public const CLOSE_REFRESH = 4001;

    /** Biggest request the app may send, in bytes. */
    public const MAX_PUBLISH = 262144;

    /** Places kept for the app and for new connections when the server is full. */
    private const RESERVED = 32;

    private const MAX_HEADERS = 8192;

    /** Bytes kept from a browser. They have nothing to say, so this is enough to read and drop it. */
    private const MAX_INPUT = 16384;

    /** A browser that does not read what it gets is disconnected past this many bytes. */
    private const MAX_OUTPUT = 1048576;

    private const REASONS = [
        200 => 'OK',
        400 => 'Bad Request',
        401 => 'Unauthorized',
        403 => 'Forbidden',
        405 => 'Method Not Allowed',
        413 => 'Content Too Large',
        426 => 'Upgrade Required',
        429 => 'Too Many Requests',
        431 => 'Request Header Fields Too Large',
        503 => 'Service Unavailable',
    ];

    /** Frames a browser may send per second. Ours only answers pings. */
    private const MAX_FRAMES = 100;

    /** How old a signed request to /publish may be, in seconds. */
    private const PUBLISH_SECONDS = 60;

    /** Seconds to finish the HTTP request. */
    public float $handshakeSeconds = 10;

    /** Seconds between pings: under 60, the idle limit of Nginx and Apache. */
    public float $pingSeconds = 25;

    /** Tabs (or devices) the same person may have open. */
    public int $maxPerPerson = 50;

    /**
     * Sites that may connect ('https://*.empresa.com.br' is accepted); empty = any. An app
     * that is not a browser sends no Origin, and passes: the token is what protects.
     *
     * @var list<string>
     */
    public array $allowedOrigins = [];

    /** Memory limit, in bytes: past it, the connections with the most data waiting are closed. */
    public int $memoryBudget;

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

    /** When the log last said connections were dropped to save memory. */
    private float $memoryLoggedAt = 0.0;

    private readonly int $limit;

    /**
     * @param int      $port  0 picks a free port (tests).
     * @param int|null $limit Browsers connected at once; null (or too many) = what PHP can follow.
     */
    public function __construct(private readonly string $host, private readonly int $port, ?int $limit = null)
    {
        $most        = self::most_connections();
        $this->limit = $limit === null ? $most : max(1, min($limit, $most));

        $this->memoryBudget = self::default_memory_budget();
    }

    /** An IPv6 address needs brackets before the port: '::1' => '[::1]'. */
    private static function bracketed(string $host): string
    {
        return str_contains($host, ':') && !str_starts_with($host, '[') ? "[{$host}]" : $host;
    }

    /**
     * Address to connect to when the server listens on $host. "0.0.0.0" and "::" mean every address of
     * the machine, and nobody can connect to them.
     *
     * @internal
     */
    public static function reachable(string $host): string
    {
        return match (self::bracketed($host)) {
            '', '0.0.0.0' => '127.0.0.1',
            '[::]'        => '[::1]',
            default       => self::bracketed($host),
        };
    }

    /** 75% of memory_limit, or 384 MB when there is no limit. If the memory ran out, PHP would end the process. */
    private static function default_memory_budget(): int
    {
        $text  = strtolower(trim((string) ini_get('memory_limit')));
        $limit = (int) $text * match (substr($text, -1)) {
            'g'     => 1024 ** 3,
            'm'     => 1024 ** 2,
            'k'     => 1024,
            default => 1,
        };

        return (int) (($limit > 0 ? $limit : 512 * 1024 ** 2) * 0.75);
    }

    /** Browsers one process can hold. */
    public static function most_connections(): int
    {
        return (defined('PHP_FD_SETSIZE') ? (int) PHP_FD_SETSIZE : 256) - self::RESERVED;
    }

    /** How many browsers can be connected at the same time. */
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
            'tcp://' . self::bracketed($this->host) . ":{$this->port}",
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
        $socket = @stream_socket_client('tcp://' . self::reachable($this->host) . ":{$this->port}", $code, $message, 0.5);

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

            // About once per second. Not exactly 1: the wait above may end a little early, and the check
            // would be left for the next second.
            if ($shouldStop !== null && microtime(true) - $checked >= 0.9) {
                $checked = microtime(true);

                if ($shouldStop()) {
                    break;
                }
            }
        }

        $this->shutdown();
    }

    /** Asks run() to end. */
    public function stop(): void
    {
        $this->stopping = true;
    }

    /** Waits up to $seconds for something to happen, and takes care of it. */
    public function tick(float $seconds): void
    {
        $read  = [];
        $write = [];

        // Connection ids are never 0, so 0 is used for the port that receives new ones.
        if ($this->listener !== null) {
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

        // false: a signal (such as SIGTERM) stopped the wait, or it failed. The short pause keeps
        // repeated failures from using the whole CPU.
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

    /** Room for one more socket in stream_select(). */
    private function has_room(): bool
    {
        return count($this->connections) < $this->limit + self::RESERVED - 16;
    }

    /**
     * Closes a connection that is not a WebSocket yet, to make room for a new one. Without this, a
     * few connections that say nothing would keep everyone out, even the app.
     *
     * It only closes older ones: whoever has just arrived did not have time to speak.
     */
    private function make_room(float $now): bool
    {
        $chosen = null;
        $best   = null;

        foreach ($this->connections as $connection) {
            if ($connection->open || $connection->since >= $now) {
                continue;
            }

            // Close first the ones already answered, then the silent ones from outside, and last the
            // ones from this machine (the app sending a message). Among equals, the oldest.
            $order = [$connection->finished ? 0 : ($connection->local ? 2 : 1), $connection->since];

            if ($best === null || $order < $best) {
                [$chosen, $best] = [$connection, $order];
            }
        }

        if ($chosen === null) {
            return false;
        }

        $this->drop($chosen);

        return true;
    }

    private function accept(): void
    {
        $now = microtime(true);

        for ($i = 0; $i < 64 && ($this->has_room() || $this->make_room($now)); $i++) {
            $socket = @stream_socket_accept($this->listener, 0, $peer);

            if ($socket === false) {
                return;
            }

            stream_set_blocking($socket, false);
            stream_set_read_buffer($socket, 0);

            $id                     = (int) $socket;
            $this->connections[$id] = new connection($id, $socket, microtime(true), self::is_local((string) $peer));
        }
    }

    private static function is_local(string $peer): bool
    {
        return preg_match('/^(127\.|\[::1\]|\[::ffff:127\.)/i', $peer) === 1;
    }

    /**
     * Too much data is waiting to be sent: closes the connections that hold the most, because they
     * stopped reading. If the memory ran out, PHP would end the process and everybody would drop.
     */
    private function save_memory(): void
    {
        if (memory_get_usage() <= $this->memoryBudget) {
            return;
        }

        $sizes = array_map(static fn (connection $connection): int => $connection->buffered(), $this->connections);
        arsort($sizes);
        $dropped = 0;

        foreach ($sizes as $id => $size) {
            // The connections are not what uses the memory: closing more of them would not help.
            if ($size < 4096 || memory_get_usage() <= $this->memoryBudget) {
                break;
            }

            $this->drop($this->connections[$id]);
            $dropped++;
        }

        if ($dropped > 0 && microtime(true) - $this->memoryLoggedAt >= 60) {
            $this->memoryLoggedAt = microtime(true);
            log::warning("WebSocket perto do limite de memória: {$dropped} conexões com mais dados parados caíram.");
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

        // Already said goodbye: it only waits to see the other side close.
        if ($connection->closing) {
            return;
        }

        $connection->lastSeen = microtime(true);
        $connection->input   .= $data;
        $this->save_memory();

        if ($connection->closing) {
            return;
        }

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

        // Everything was sent: stop sending and wait for the other side to close, so nothing is lost
        // on the way.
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
        $this->save_memory();
    }

    /** Sends the goodbye message and closes as soon as it leaves. */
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

        // The connection dropped while it was being used: nothing else is sent to it.
        $connection->closing = true;
        $connection->input   = $connection->output = $connection->partial = '';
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

    /** What depends on time: slow requests, pings, lost connections and the end of the login. */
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
     * Turns the HTTP request into a WebSocket. The token comes in the subprotocol header: the browser
     * cannot send other headers here, and in the address the token would appear in the logs.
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

        $origin = $headers['origin'] ?? '';

        if ($this->allowedOrigins !== [] && $origin !== '' && !cors::origin_allowed($origin, $this->allowedOrigins)) {
            $this->respond($connection, 403);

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
     * A request from the app. The signature proves that it came from the app and when.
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

        // No signature, or an old one: refuse it before its body uses memory.
        $signature = $headers['x-signature'] ?? '';
        $timestamp = $headers['x-timestamp'] ?? '';

        if ($signature === '' || $timestamp === '') {
            $this->respond($connection, 401, ['message' => webhook_signature::MISSING]);

            return;
        }

        if (abs(time() - (int) $timestamp) > self::PUBLISH_SECONDS) {
            $this->respond($connection, 401, ['message' => webhook_signature::EXPIRED]);

            return;
        }

        if (strlen($connection->input) < $start + $length) {
            // cURL may wait for this answer before sending a big body.
            if (strlen($connection->input) === $start && strtolower($headers['expect'] ?? '') === '100-continue') {
                $this->send($connection, "HTTP/1.1 100 Continue\r\n\r\n");
            }

            return;
        }

        $body    = substr($connection->input, $start, $length);
        $problem = webhook_signature::check(
            $body,
            $signature,
            $timestamp,
            websocket::publish_secrets(),
            self::PUBLISH_SECONDS
        );

        if ($problem !== null) {
            $this->respond($connection, 401, ['message' => $problem]);

            return;
        }

        $data    = json_decode($body, true);
        $action  = $data['action'] ?? null;
        $targets = [];

        // One connection counts once, even if the person is logged in on two guards.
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
            $this->count_frame($connection);

            match ($frame['opcode']) {
                frame::PING  => $this->send($connection, frame::encode($frame['content'], frame::PONG)),
                frame::PONG  => null,
                frame::CLOSE => $this->answer_close($connection, $frame['content']),
                default      => $this->read_message($connection, $frame),
            };
        }
    }

    /** Closes a browser that sends too many frames: it would take the time of all the others. */
    private function count_frame(connection $connection): void
    {
        if ($connection->lastSeen - $connection->framesSince >= 1) {
            $connection->framesSince = $connection->lastSeen;
            $connection->frames      = 0;
        }

        if (++$connection->frames > self::MAX_FRAMES) {
            throw new protocol_error('too many messages', 1008);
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
     * A message from the browser: checked by the rules of the standard, and dropped.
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
