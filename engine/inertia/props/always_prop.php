<?php

namespace MUCRM\engine\inertia\props;

/**
 * Always sent, including on partial reloads that did not ask for it (e.g. errors).
 *
 *   'errors' => inertia()->always(fn () => $errors)
 */
final class always_prop extends prop
{
}
