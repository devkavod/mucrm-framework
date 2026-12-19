<?php

namespace MUCRM\engine\websocket;

/**
 * The client broke the WebSocket protocol (RFC 6455). The exception code is the close
 * code sent back: 1002 (bad frame), 1007 (text that is not UTF-8) or 1009 (too big).
 */
final class protocol_error extends \RuntimeException
{
}
