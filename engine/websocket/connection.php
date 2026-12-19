<?php

namespace MUCRM\engine\websocket;

/**
 * One open socket on the server: first an HTTP request and, when it is a browser with a
 * valid token, a WebSocket. Only data; the rules are in server.
 *
 * @internal
 */
final class connection
{
    /** Bytes received and not processed yet. */
    public string $input = '';

    /** Bytes waiting to be sent. */
    public string $output = '';

    /** Did the handshake finish? Before that, it is plain HTTP. */
    public bool $open = false;

    /** @var list<string> Who is on the other side (websocket::address()). */
    public array $addresses = [];

    /** When the login session ends: the server closes the connection. */
    public int $until = 0;

    /** A message split in several frames: what arrived so far, and its type. */
    public string $partial = '';

    public ?int $partialOpcode = null;

    /** Already answered or said goodbye: nothing else is sent, and it closes by $closeAt. */
    public bool $closing = false;

    public float $closeAt = 0.0;

    /** Did our side already stop sending? */
    public bool $finished = false;

    public float $lastSeen;

    public float $lastPing;

    /**
     * @param resource $socket
     * @param float    $since  When it connected (microtime).
     */
    public function __construct(public readonly int $id, public $socket, public readonly float $since)
    {
        $this->lastSeen = $since;
        $this->lastPing = $since;
    }
}
