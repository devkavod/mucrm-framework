<?php

namespace MUCRM\engine\websocket;

/**
 * One connection open on the server. It starts as an HTTP request and, when a browser shows a
 * valid token, becomes a WebSocket. This class only holds the data; the rules are in server.
 *
 * @internal
 */
final class connection
{
    /** Bytes received and not processed yet. */
    public string $input = '';

    /** Bytes waiting to be sent. */
    public string $output = '';

    /** Is it already a WebSocket? Before that, it is plain HTTP. */
    public bool $open = false;

    /** @var list<string> Who is on the other side (websocket::address()). */
    public array $addresses = [];

    /** When the login session ends: the server closes the connection. */
    public int $until = 0;

    /** A message that comes in several pieces (frames): what arrived so far, and its type. */
    public string $partial = '';

    public ?int $partialOpcode = null;

    /** Already answered or said goodbye: nothing else is sent, and it closes at $closeAt at the latest. */
    public bool $closing = false;

    public float $closeAt = 0.0;

    /** Did our side already stop sending? */
    public bool $finished = false;

    /** Frames received since $framesSince, about one second ago. */
    public int $frames = 0;

    public float $framesSince = 0.0;

    public float $lastSeen;

    public float $lastPing;

    /**
     * @param resource $socket
     * @param float    $since  When it connected (microtime).
     * @param bool     $local  It comes from this machine: the app, or a proxy that passes on the browsers.
     */
    public function __construct(
        public readonly int $id,
        public $socket,
        public readonly float $since,
        public readonly bool $local = false,
    ) {
        $this->lastSeen = $since;
        $this->lastPing = $since;
    }

    /** Bytes held in memory for this connection. */
    public function buffered(): int
    {
        return strlen($this->input) + strlen($this->output) + strlen($this->partial);
    }
}
