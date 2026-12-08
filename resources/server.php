<?php

/**
 * Roteador do "php mucrm serve" (servidor embutido do PHP, só para desenvolvimento).
 *
 * Arquivo que existe em public/ (build do Vite, imagens, uploads) é entregue direto pelo
 * servidor embutido; todo o resto vai para o public/index.php, como o .htaccess faz no Apache.
 */

$public = rtrim((string) $_SERVER['DOCUMENT_ROOT'], '/\\');
$path   = rawurldecode((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH));

if ($path !== '/' && !str_contains($path, '..') && is_file($public . $path)) {
    return false;
}

$_SERVER['SCRIPT_NAME']     = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = $public . '/index.php';

require $public . '/index.php';
