<?php

if (!defined('MUCRM_ROOT')) {
    define('MUCRM_ROOT', realpath(dirname(__DIR__)) ?: dirname(__DIR__));
}

if (!defined('MUCRM_BASE_PATH')) {
    define('MUCRM_BASE_PATH', str_replace('\\', '/', (string) MUCRM_ROOT));
}

if (!defined('MUCRM_APP_PATH')) {
    define('MUCRM_APP_PATH', MUCRM_ROOT . DIRECTORY_SEPARATOR . 'app');
}
