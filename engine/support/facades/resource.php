<?php

namespace MUCRM\engine\support\facades;

/**
 * Facade do serviço 'resource' (o engine não o registra; registre-o no
 * eloquent\container antes de usar).
 *
 * @deprecated Sem serviço correspondente no engine; será removida na 2.0. Use o
 *             serviço registrado diretamente pelo container.
 */
class resource extends facade
{
    protected static function get_facade_accessor(): string
    {
        return 'resource';
    }
}
