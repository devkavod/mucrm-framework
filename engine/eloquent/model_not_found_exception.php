<?php

namespace MUCRM\engine\eloquent;

/**
 * Thrown when find_or_fail() or first_or_fail() finds nothing. If the code does not catch it, the
 * visitor gets a 404 answer (page or JSON). It is not reported as an error of the site.
 */
class model_not_found_exception extends \Exception
{
}
