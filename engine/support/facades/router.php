<?php

namespace MUCRM\engine\support\facades;

/**
 * Alias legado da facade uri (v2 → v3).
 *
 * Preferir: use MUCRM\engine\support\facades\uri;
 *
 * Mantido via class_alias para compatibilidade total com plugins e rotas existentes.
 */
if (!class_exists(__NAMESPACE__ . '\\router', false)) {
    class_alias(uri::class, __NAMESPACE__ . '\\router');
}
