<?php

namespace MUCRM\engine\websocket;

/**
 * The browser sent something outside the WebSocket standard (RFC 6455). The exception code is the
 * code sent back: 1002 (bad frame), 1007 (text that is not UTF-8) or 1009 (too big).
 */
final class protocol_error extends \RuntimeException
{
}
