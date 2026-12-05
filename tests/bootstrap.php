<?php

/**
 * Bootstrap dos testes do framework.
 *
 * Usa uma raiz de projeto temporária (MUCRM_BASE_PATH) para que logs e arquivos
 * gerados durante os testes não caiam dentro do repositório.
 */

$basePath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mucrm-framework-tests';

if (!is_dir($basePath . '/storage/logs')) {
    mkdir($basePath . '/storage/logs', 0777, true);
}

define('MUCRM_BASE_PATH', $basePath);

require dirname(__DIR__) . '/vendor/autoload.php';

require_once dirname(__DIR__) . '/engine/core/helpers.php';
