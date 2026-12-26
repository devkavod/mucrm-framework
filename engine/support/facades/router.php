<?php

namespace MUCRM\engine\support\facades;

/**
 * Another name for the uri facade: router::get() is the same as uri::get().
 *
 * Prefer: use MUCRM\engine\support\facades\uri;
 */
if (!class_exists(__NAMESPACE__ . '\\router', false)) {
    class_alias(uri::class, __NAMESPACE__ . '\\router');
}
