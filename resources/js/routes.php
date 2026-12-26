<?php

/**
 * Read by the mucrm() Vite plugin on npm run dev and npm run build.
 * Not a command for you to run: prints the named routes as JSON and exits.
 *
 *   php routes.php C:/project
 */

$root = $argv[1] ?? getcwd();
$root = rtrim(str_replace('\\', '/', $root), '/');

if (!is_file($root . '/vendor/autoload.php')) {
    fwrite(STDERR, "mucrm: vendor/autoload.php not found in {$root}\n");
    exit(1);
}

require $root . '/vendor/autoload.php';

\MUCRM\engine\foundation\autoload_runtime::boot($root);

$json = \MUCRM\engine\support\js_routes::client_json();

if ($json === '' || $json[0] !== '{') {
    fwrite(STDERR, "mucrm: named routes were not valid JSON.\n");
    exit(1);
}

fwrite(STDOUT, $json);
