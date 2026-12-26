<?php

namespace MUCRM\engine\inertia\props;

/**
 * A prop that is always sent, even when the page asks for only some other props (e.g. errors).
 *
 *   'errors' => inertia()->always(fn () => $errors)
 */
final class always_prop extends prop
{
}
