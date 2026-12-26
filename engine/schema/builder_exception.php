<?php

namespace MUCRM\engine\schema;

use RuntimeException;

/**
 * Error in the description of a table (invalid name, something the database
 * does not have, and so on).
 */
final class builder_exception extends RuntimeException
{
}
