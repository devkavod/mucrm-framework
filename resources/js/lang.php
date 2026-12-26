<?php

/**
 * Read by the mucrm() Vite plugin on npm run dev and npm run build.
 * Not a command for you to run: prints the texts of every language as JSON and exits.
 *
 *   php lang.php C:/project
 *
 * Output: { "pt_BR": { "app": {...}, ... }, "en": { ... } }
 */

$root = $argv[1] ?? getcwd();
$root = rtrim(str_replace('\\', '/', $root), '/');

if (!is_file($root . '/vendor/autoload.php')) {
    fwrite(STDERR, "mucrm: vendor/autoload.php not found in {$root}\n");
    exit(1);
}

require $root . '/vendor/autoload.php';

\MUCRM\engine\foundation\autoload_runtime::boot($root);

try {
    $json = \MUCRM\engine\support\lang_compiler::export_json();
} catch (Throwable $e) {
    fwrite(STDERR, 'mucrm: failed to export locales: ' . $e->getMessage() . "\n");
    exit(1);
}

if ($json === '' || $json[0] !== '{') {
    fwrite(STDERR, "mucrm: locale catalogs were not valid JSON.\n");
    exit(1);
}

fwrite(STDOUT, $json);
