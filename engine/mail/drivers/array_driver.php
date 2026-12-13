<?php

namespace MUCRM\engine\mail\drivers;

use MUCRM\engine\mail\message;

/**
 * Não envia: guarda as mensagens na memória do processo. Para testes e
 * scripts que conferem o que sairia.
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
