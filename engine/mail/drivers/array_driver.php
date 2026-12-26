<?php

namespace MUCRM\engine\mail\drivers;

use MUCRM\engine\mail\message;

/**
 * Does not send: keeps the messages in memory. For tests and scripts that check what would
 * have been sent.
 *
 *   array_driver::messages();   // list<message>
 *   array_driver::flush();
 */
final class array_driver implements mail_driver
{
    /** @var list<message> */
    private static array $messages = [];

    /** Keeps the message in the list. */
    public function send(message $message): void
    {
        self::$messages[] = $message;
    }

    /** @return list<message> The messages kept so far. */
    public static function messages(): array
    {
        return self::$messages;
    }

    /** Empties the list. */
    public static function flush(): void
    {
        self::$messages = [];
    }
}
