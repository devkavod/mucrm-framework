<?php

namespace MUCRM\engine\mail\drivers;

use MUCRM\engine\mail\message;

/**
 * Does not send: keeps the messages in process memory. For tests and
 * scripts that check what would have gone out.
 *
 *   array_driver::messages();   // list<message>
 *   array_driver::flush();
 */
final class array_driver implements mail_driver
{
    /** @var list<message> */
    private static array $messages = [];

    public function send(message $message): void
    {
        self::$messages[] = $message;
    }

    /** @return list<message> */
    public static function messages(): array
    {
        return self::$messages;
    }

    public static function flush(): void
    {
        self::$messages = [];
    }
}
