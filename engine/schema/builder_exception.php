<?php

namespace MUCRM\engine\schema;

use RuntimeException;

/**
 * Error in schema definition or compilation (invalid name, feature the database
 * does not support, and so on).
 */
final class builder_exception extends RuntimeException
{
}
