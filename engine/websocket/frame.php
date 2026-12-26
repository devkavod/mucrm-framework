<?php

namespace MUCRM\engine\websocket;

/**
 * Reads and writes WebSocket frames, the packets a message travels in (RFC 6455, section 5).
 *
 *   byte 1:  FIN (1 bit), RSV (3 bits, always 0 here), opcode (4 bits)
 *   byte 2:  MASK (1 bit), length (7 bits; 126 = next 2 bytes, 127 = next 8 bytes)
 *   4 bytes: mask key (only from the browser to the server)
 *   rest:    content
 */
final class frame
{
    public const CONTINUATION = 0x0;
    public const TEXT         = 0x1;
    public const BINARY       = 0x2;
    public const CLOSE        = 0x8;
    public const PING         = 0x9;
    public const PONG         = 0xA;

    private const OPCODES = [self::CONTINUATION, self::TEXT, self::BINARY, self::CLOSE, self::PING, self::PONG];

    /** A frame from the server: whole and without a mask (only browsers have to mask theirs). */
    public static function encode(string $content, int $opcode = self::TEXT): string
    {
        $length = strlen($content);
        $first  = chr(0x80 | $opcode);

        if ($length < 126) {
            return $first . chr($length) . $content;
        }

        if ($length < 65536) {
            return $first . chr(126) . pack('n', $length) . $content;
        }

        return $first . chr(127) . pack('J', $length) . $content;
    }

    /** Close frame: the code and a short reason. */
    public static function close(int $code, string $reason = ''): string
    {
        return self::encode(pack('n', $code) . substr($reason, 0, 120), self::CLOSE);
    }

    /**
     * Takes the next frame of a browser out of $buffer. Returns null when it has not arrived
     * completely yet.
     *
     * @param int $limit Biggest content accepted, in bytes.
     * @return array{final: bool, opcode: int, content: string}|null
     *
     * @throws protocol_error When the frame does not follow the standard or is too big.
     */
    public static function take(string &$buffer, int $limit): ?array
    {
        if (strlen($buffer) < 2) {
            return null;
        }

        $first  = ord($buffer[0]);
        $second = ord($buffer[1]);
        $final  = ($first & 0x80) !== 0;
        $opcode = $first & 0x0F;
        $length = $second & 0x7F;
        $offset = 2;

        if (($first & 0x70) !== 0) {
            throw new protocol_error('RSV bits without an extension', 1002);
        }

        if (!in_array($opcode, self::OPCODES, true)) {
            throw new protocol_error('unknown opcode', 1002);
        }

        if (($second & 0x80) === 0) {
            throw new protocol_error('frame without a mask', 1002);
        }

        // Control frames (close, ping, pong) are small and never split.
        if ($opcode >= self::CLOSE && (!$final || $length > 125)) {
            throw new protocol_error('invalid control frame', 1002);
        }

        if ($length === 126) {
            if (strlen($buffer) < 4) {
                return null;
            }

            $length = unpack('n', $buffer, 2)[1];
            $offset = 4;
        } elseif ($length === 127) {
            if (strlen($buffer) < 10) {
                return null;
            }

            $length = unpack('J', $buffer, 2)[1];
            $offset = 10;
        }

        // Check the size before waiting for the content. A size too big for PHP appears as negative.
        if ($length < 0 || $length > $limit) {
            throw new protocol_error('message too big', 1009);
        }

        if (strlen($buffer) < $offset + 4 + $length) {
            return null;
        }

        $mask    = substr($buffer, $offset, 4);
        $content = substr($buffer, $offset + 4, $length);
        $buffer  = substr($buffer, $offset + 4 + $length);

        if ($length > 0) {
            $content ^= str_pad($mask, $length, $mask);
        }

        return ['final' => $final, 'opcode' => $opcode, 'content' => $content];
    }
}
