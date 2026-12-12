<?php

/**
 * Lido pelo plugin mucrm() do Vite no npm run dev e no npm run build.
 * Não é um comando: imprime o JSON das rotas nomeadas e nada mais.
 *
 *   php routes.php C:/projeto
 */

$root = $argv[1] ?? getcwd();
$root = rtrim(str_replace('\\', '/', $root), '/');

if (!is_file($root . '/vendor/autoload.php')) {
    fwrite(STDERR, "mucrm: não achei vendor/autoload.php em {$root}\n");
    exit(1);
}

require $root . '/vendor/autoload.php';

\MUCRM\engine\foundation\autoload_runtime::boot($root);

$json = \MUCRM\engine\support\js_routes::client_json();

if ($json === '' || $json[0] !== '{') {
    fwrite(STDERR, "mucrm: a lista de rotas não veio como JSON.\n");
    exit(1);
}

fwrite(STDOUT, $json);
