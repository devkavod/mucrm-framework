<?php

/**
 * Bootstrap dos testes do framework.
 *
 * Usa uma raiz de projeto temporária para que logs e arquivos gerados durante os
 * testes não caiam dentro do repositório. As constantes MUCRM_* já vêm do
 * engine/autoload.php (o PHPUnit carrega o autoload do Composer antes deste
 * arquivo), então a raiz temporária vai direto para o kernel, que a consulta
 * antes das constantes.
 */

// Uma pasta por processo: duas execuções ao mesmo tempo não apagam os arquivos uma da outra.
$basePath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mucrm-framework-tests-' . getmypid();

register_shutdown_function(static function () use ($basePath): void {
    if (!is_dir($basePath)) {
        return;
    }

    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($basePath, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );

    foreach ($items as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }

    @rmdir($basePath);
});

if (!is_dir($basePath . '/storage/logs')) {
    mkdir($basePath . '/storage/logs', 0777, true);
}

require dirname(__DIR__) . '/vendor/autoload.php';

(new ReflectionProperty(\MUCRM\engine\core\kernel::class, 'base_path'))
    ->setValue(null, str_replace('\\', '/', $basePath));

require_once dirname(__DIR__) . '/engine/core/helpers.php';

// A janela de repetição do exception_reporter fica em memória: no cache em arquivo, ela
// sobreviveria entre execuções da suíte e esconderia o relato no teste seguinte.
\MUCRM\engine\support\exception_reporter::use_store(new \MUCRM\engine\cache\array_cache('exceptions'));
