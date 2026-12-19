<?php

namespace MUCRM\Tests\websocket;

use MUCRM\engine\core\config;
use MUCRM\engine\websocket\frame;
use MUCRM\engine\websocket\protocol_error;
use MUCRM\engine\websocket\token;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * As duas peças sem rede: os frames da RFC 6455 (byte a byte, com os exemplos da própria
 * RFC) e o passe assinado que o navegador mostra ao conectar.
 */
class frame_and_token_test extends TestCase
{
    private const KEY = 'chave-do-teste-de-websocket-0123456789abcdef';

    private mixed $savedKey = null;

    private mixed $savedPrevious = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->savedKey      = config::get('system.app_key');
        $this->savedPrevious = config::get('system.previous_keys');

        config::set('system.app_key', self::KEY);
        config::set('system.previous_keys', null);
    }

    protected function tearDown(): void
    {
        config::set('system.app_key', $this->savedKey);
        config::set('system.previous_keys', $this->savedPrevious);

        parent::tearDown();
    }

    /** Frame como o navegador manda: com máscara. */
    private static function masked(string $content, int $first = 0x81, string $mask = "\x37\xfa\x21\x3d"): string
    {
        $length = strlen($content);
        $header = chr($first);

        if ($length < 126) {
            $header .= chr(0x80 | $length);
        } elseif ($length < 65536) {
            $header .= chr(0x80 | 126) . pack('n', $length);
        } else {
            $header .= chr(0x80 | 127) . pack('J', $length);
        }

        $masked = '';

        for ($i = 0; $i < $length; $i++) {
            $masked .= $content[$i] ^ $mask[$i % 4];
        }

        return $header . $mask . $masked;
    }

    // ─── Frames ──────────────────────────────────────────────────────────────

    public function test_examples_from_the_rfc(): void
    {
        // Seção 5.7: "Hello" sem máscara (servidor) e com máscara (navegador).
        $this->assertSame("\x81\x05\x48\x65\x6c\x6c\x6f", frame::encode('Hello'));

        $buffer = "\x81\x85\x37\xfa\x21\x3d\x7f\x9f\x4d\x51\x58";
        $this->assertSame(['final' => true, 'opcode' => frame::TEXT, 'content' => 'Hello'], frame::take($buffer, 1000));
        $this->assertSame('', $buffer);

        // Binário de 256 bytes e de 64 KB: o tamanho em 2 e em 8 bytes.
        $this->assertStringStartsWith("\x82\x7E\x01\x00", frame::encode(str_repeat('a', 256), frame::BINARY));
        $this->assertStringStartsWith("\x82\x7F\x00\x00\x00\x00\x00\x01\x00\x00", frame::encode(str_repeat('a', 65536), frame::BINARY));
    }

    #[DataProvider('sizes')]
    public function test_each_size_arrives_complete(int $size): void
    {
        $content = $size === 0 ? '' : substr(str_repeat('fatura paga ', intdiv($size, 12) + 1), 0, $size);
        $buffer  = self::masked($content) . 'resto';

        $this->assertSame($content, frame::take($buffer, 200000)['content']);
        $this->assertSame('resto', $buffer, 'o que vem depois fica para o próximo frame');
    }

    /** @return array<string, array{int}> */
    public static function sizes(): array
    {
        return ['vazio' => [0], '1' => [1], '125' => [125], '126' => [126], '127' => [127], '65535' => [65535], '65536' => [65536], '70001' => [70001]];
    }

    public function test_frame_in_pieces_waits_for_the_rest(): void
    {
        foreach ([10, 300, 70000] as $size) {
            $whole = self::masked(str_repeat('x', $size));

            // Corta em cada ponto do cabeçalho e perto do fim.
            foreach ([0, 1, 2, 3, 5, 9, 12, strlen($whole) - 1] as $cut) {
                $buffer = substr($whole, 0, min($cut, strlen($whole) - 1));
                $before = $buffer;

                $this->assertNull(frame::take($buffer, 100000));
                $this->assertSame($before, $buffer, 'nada é consumido antes de chegar tudo');
            }
        }
    }

    public function test_close_frame(): void
    {
        $this->assertSame("\x88\x02\x03\xE8", frame::close(1000));
        $this->assertSame("\x88\x09\x03\xF4restart", frame::close(1012, 'restart'));

        // Frame de controle nunca passa de 125 bytes.
        $this->assertLessThanOrEqual(127, strlen(frame::close(1000, str_repeat('a', 500))));
    }

    #[DataProvider('broken_frames')]
    public function test_broken_frames_have_the_code_of_the_rfc(string $bytes, int $code): void
    {
        $this->expectException(protocol_error::class);
        $this->expectExceptionCode($code);

        frame::take($bytes, 1000);
    }

    /** @return array<string, array{string, int}> */
    public static function broken_frames(): array
    {
        return [
            'sem máscara'              => ["\x81\x05Hello", 1002],
            'bit RSV ligado'           => ["\xC1\x85\x37\xfa\x21\x3d\x7f\x9f\x4d\x51\x58", 1002],
            'opcode desconhecido'      => ["\x83\x80\x00\x00\x00\x00", 1002],
            'ping dividido'            => ["\x09\x80\x00\x00\x00\x00", 1002],
            'ping com mais de 125'     => ["\x89\xFE\x00\x7E\x00\x00\x00\x00", 1002],
            'maior que o limite'       => ["\x81\xFE\x03\xE9", 1009],
            'tamanho de 8 bytes'       => ["\x81\xFF\x00\x00\x00\x00\x7F\xFF\xFF\xFF", 1009],
            'tamanho com o 64º bit'    => ["\x81\xFF\xFF\xFF\xFF\xFF\xFF\xFF\xFF\xFF", 1009],
        ];
    }

    // ─── Token ───────────────────────────────────────────────────────────────

    public function test_token_says_who_and_until_when(): void
    {
        $now   = 1_800_000_000;
        $token = token::issue(['users:15', 'admins:2'], $now + 900, $now);

        // Cabe num subprotocolo do WebSocket: só caracteres de "token" do HTTP.
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/', $token);
        $this->assertSame(['to' => ['users:15', 'admins:2'], 'until' => $now + 900], token::read($token, $now));
    }

    public function test_token_has_to_be_used_within_a_minute(): void
    {
        $now   = 1_800_000_000;
        $token = token::issue(['users:15'], $now + 900, $now);

        $this->assertNotNull(token::read($token, $now + 60));
        $this->assertNull(token::read($token, $now + 61));

        // A sessão acaba antes do minuto: vale o fim da sessão.
        $short = token::issue(['users:15'], $now + 10, $now);
        $this->assertNotNull(token::read($short, $now + 9));
        $this->assertNull(token::read($short, $now + 10));
    }

    public function test_tampered_token_is_refused(): void
    {
        $now                   = 1_800_000_000;
        $token                 = token::issue(['users:15'], $now + 900, $now);
        [$content, $signature] = explode('.', $token);

        // Trocar o destinatário e manter a assinatura.
        $data   = json_decode(base64_decode(strtr($content, '-_', '+/')), true);
        $forged = rtrim(strtr(base64_encode(json_encode(['to' => ['admins:1']] + $data)), '+/', '-_'), '=');

        foreach (["{$forged}.{$signature}", $content, "{$content}.", ".{$signature}", "{$token}.x", '', '.', 'x.y', $content . '.' . strrev($signature)] as $bad) {
            $this->assertNull(token::read($bad, $now), $bad);
        }
    }

    public function test_token_of_another_app_is_refused_and_key_change_is_smooth(): void
    {
        $now   = 1_800_000_000;
        $token = token::issue(['users:15'], $now + 900, $now);

        config::set('system.app_key', 'outra-chave-de-outro-sistema-0123456789abcdef');
        $this->assertNull(token::read($token, $now));

        // key:rotate: a chave anterior ainda confere.
        config::set('system.previous_keys', [self::KEY]);
        $this->assertNotNull(token::read($token, $now));
    }

    public function test_without_app_key_there_is_no_token(): void
    {
        config::set('system.app_key', '');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('O WebSocket');

        token::issue(['users:15'], time() + 900);
    }
}
