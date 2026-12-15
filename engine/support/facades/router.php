<?php

namespace MUCRM\engine\support\facades;

/**
 * Legacy alias of the uri facade (v2 → v3).
 *
 * Prefer: use MUCRM\engine\support\facades\uri;
 *
 * Kept via class_alias so existing plugins and routes keep working.
 */
if (!class_exists(__NAMESPACE__ . '\\router', false)) {
    class_alias(uri::class, __NAMESPACE__ . '\\router');
}
