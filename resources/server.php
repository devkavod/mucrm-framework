<?php

/**
 * Roteador do "php mucrm serve" (servidor embutido do PHP, só para desenvolvimento).
 *
 * Faz o mesmo que o .htaccess de public/ no Apache: arquivo que existe em public/ (build do
 * Vite, imagens, uploads) e pasta com index.php (ex.: public/install) são entregues direto
 * pelo servidor embutido; todo o resto vai para o public/index.php.
 */

$public = rtrim((string) $_SERVER['DOCUMENT_ROOT'], '/\\');
$path   = rawurldecode((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH));

if ($path !== '/' && !str_contains($path, '..')) {
    $file = $public . $path;

    if (is_file($file) || is_file(rtrim($file, '/') . '/index.php')) {
        return false;
    }
}

$_SERVER['SCRIPT_NAME']     = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = $public . '/index.php';

require $public . '/index.php';
