<?php

namespace MUCRM\engine\inertia\props;

/**
 * Sempre enviada, inclusive em partial reloads que não a pediram (ex.: errors).
 *
 *   'errors' => inertia()->always(fn () => $errors)
 */
final class always_prop extends prop
{
}
