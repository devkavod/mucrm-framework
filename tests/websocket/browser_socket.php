<?php

namespace MUCRM\Tests\websocket;

/**
 * O outro lado da conexão nos testes: um socket TCP que fala HTTP e WebSocket como um
 * navegador (ou como um navegador quebrado, porque os bytes são do teste).
 *
 * $pump roda enquanto se espera a resposta: com o servidor no mesmo processo, é o tick().
 */
final class browser_socket
{
    public const KEY = 'dGhlIHNhbXBsZSBub25jZQ==';

    /** @var resource */
    public $socket;

    public string $received = '';

    /** @param callable(): void $pump */
    public function __construct(string $address, private $pump)
    {
        $socket = stream_socket_client("tcp://{$address}", $code, $message, 3);

        if ($socket === false) {
            throw new \RuntimeException("Não conectou em {$address}: {$message}");
        }

        stream_set_blocking($socket, false);
        $this->socket = $socket;
    }

    /** Pedido de conexão igual ao do navegador; $headers troca (ou tira, com null) uma linha. */
    public static function upgrade(string $token, array $headers = []): string
    {
        $headers += [
            'Host'                   => 'portal.empresa.com.br',
            'Upgrade'                => 'websocket',
            'Connection'             => 'keep-alive, Upgrade',
            'Sec-WebSocket-Key'      => self::KEY,
            'Sec-WebSocket-Version'  => '13',
            'Sec-WebSocket-Protocol' => "mucrm, {$token}",
            'Origin'                 => 'https://portal.empresa.com.br',
        ];

        return self::request('GET /ws HTTP/1.1', $headers);
    }

    /** @param array<string, string|null> $headers */
    public static function request(string $line, array $headers, string $body = ''): string
    {
        $text = $line . "\r\n";

        foreach ($headers as $name => $value) {
            $text .= $value === null ? '' : "{$name}: {$value}\r\n";
        }

        return $text . "\r\n" . $body;
    }

    /** Frame do navegador, com máscara. */
    public static function frame(string $content, int $first = 0x81): string
    {
        $mask   = random_bytes(4);
        $length = strlen($content);
        $size   = $length < 126 ? chr(0x80 | $length) : chr(0x80 | 126) . pack('n', $length);

        return chr($first) . $size . $mask . ($length === 0 ? '' : $content ^ str_pad($mask, $length, $mask));
    }

    public function write(string $bytes): void
    {
        while ($bytes !== '') {
            $sent = @fwrite($this->socket, $bytes);

            if ($sent === false) {
                return;
            }

            $bytes = substr($bytes, $sent);
            ($this->pump)();
        }
    }

    /** Lê o que chegou até $done($received) ser verdade, ou até o tempo acabar. */
    public function wait(callable $done, float $seconds = 5): bool
    {
        $deadline = microtime(true) + $seconds;

        do {
            ($this->pump)();
            $this->received .= (string) @fread($this->socket, 1048576);

            if ($done($this->received)) {
                return true;
            }
        } while (microtime(true) < $deadline);

        return false;
    }

    /** A resposta HTTP inteira (o servidor fecha depois dela). */
    public function response(): string
    {
        $this->wait(fn (): bool => feof($this->socket));

        $response       = $this->received;
        $this->received = '';

        return $response;
    }

    public function status(): int
    {
        return preg_match('#^HTTP/1\.1 (\d{3}) #', $this->response(), $match) === 1 ? (int) $match[1] : 0;
    }

    /** Conecta de verdade; devolve os cabeçalhos da resposta. */
    public function open(string $token): string
    {
        $this->write(self::upgrade($token));
        $this->wait(static fn (string $received): bool => str_contains($received, "\r\n\r\n"));

        [$headers, $this->received] = array_pad(explode("\r\n\r\n", $this->received, 2), 2, '');

        return $headers;
    }

    /**
     * Próximo frame do servidor: [opcode, conteúdo]; null se não chegou nada no tempo.
     *
     * @return array{int, string}|null
     */
    public function next(float $seconds = 5): ?array
    {
        $frame = null;

        $this->wait(function () use (&$frame): bool {
            $frame = $this->take();

            return $frame !== null || feof($this->socket);
        }, $seconds);

        return $frame;
    }

    /** Próxima mensagem com evento (pula ping e a mensagem vazia de "estou vivo"). */
    public function message(float $seconds = 5): ?array
    {
        while (($frame = $this->next($seconds)) !== null) {
            $data = $frame[0] === 0x1 ? json_decode($frame[1], true) : null;

            if (isset($data['event'])) {
                return $data;
            }
        }

        return null;
    }

    /** Código do frame de fechamento; 0 se a conexão caiu sem ele. */
    public function close_code(float $seconds = 5): int
    {
        while (($frame = $this->next($seconds)) !== null) {
            if ($frame[0] === 0x8) {
                return unpack('n', $frame[1])[1];
            }
        }

        return 0;
    }

    public function closed(float $seconds = 5): bool
    {
        return $this->wait(fn (): bool => feof($this->socket), $seconds);
    }

    public function close(): void
    {
        is_resource($this->socket) && fclose($this->socket);
    }

    /** @return array{int, string}|null */
    private function take(): ?array
    {
        if (strlen($this->received) < 2) {
            return null;
        }

        $length = ord($this->received[1]);
        $offset = 2;

        if ($length === 126 || $length === 127) {
            $offset = $length === 126 ? 4 : 10;

            if (strlen($this->received) < $offset) {
                return null;
            }

            $length = unpack($length === 126 ? 'n' : 'J', $this->received, 2)[1];
        }

        if (strlen($this->received) < $offset + $length) {
            return null;
        }

        $frame          = [ord($this->received[0]) & 0x0F, substr($this->received, $offset, $length)];
        $this->received = substr($this->received, $offset + $length);

        return $frame;
    }
}
