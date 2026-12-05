<?php

namespace MUCRM\engine\schema;

use RuntimeException;

/**
 * Erro na definição ou na compilação do schema (nome inválido, recurso não suportado
 * pelo banco etc.).
 */
final class builder_exception extends RuntimeException
{
}
