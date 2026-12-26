<?php

/**
 * Router of "php mucrm serve" (PHP's built-in server, only for development).
 *
 * Does the same as the .htaccess of public/ on Apache: a file that exists in public/ (Vite build,
 * images, uploads) and a folder with an index.php (e.g. public/install) are delivered directly
 * by the built-in server; everything else goes to public/index.php.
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
