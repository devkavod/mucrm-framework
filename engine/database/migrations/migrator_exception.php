<?php

namespace MUCRM\engine\database\migrations;

use RuntimeException;

/**
 * Error while creating, running, or rolling back migrations.
 */
final class migrator_exception extends RuntimeException
{
}
