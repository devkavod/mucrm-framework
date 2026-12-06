<?php

/**
 * Constantes de caminho da aplicação, carregadas pelo autoload do Composer
 * ("files" do composer.json do pacote): disponíveis antes do boot, sem nenhum
 * arquivo no projeto.
 *
 * - MUCRM_ROOT:      raiz da aplicação (o projeto que instalou o pacote).
 * - MUCRM_BASE_PATH: a mesma raiz, com separador "/".
 * - MUCRM_APP_PATH:  pasta app/ da aplicação.
 *
 * A raiz vem do Composer (InstalledVersions::getRootPackage()), o que funciona com
 * o engine em vendor/ ou em qualquer pasta. Uma constante já definida (ex.: pelos
 * testes) é mantida.
 */

if (!defined('MUCRM_ROOT')) {
    $mucrmRoot = class_exists(\Composer\InstalledVersions::class)
        ? (string) (\Composer\InstalledVersions::getRootPackage()['install_path'] ?? '')
        : '';

    if ($mucrmRoot === '') {
        // Sem Composer 2: engine em app/engine, raiz dois níveis acima.
        $mucrmRoot = dirname(__DIR__, 2);
    }

    define('MUCRM_ROOT', rtrim(realpath($mucrmRoot) ?: $mucrmRoot, '/\\'));

    unset($mucrmRoot);
}

if (!defined('MUCRM_BASE_PATH')) {
    define('MUCRM_BASE_PATH', str_replace('\\', '/', (string) MUCRM_ROOT));
}

if (!defined('MUCRM_APP_PATH')) {
    define('MUCRM_APP_PATH', MUCRM_ROOT . DIRECTORY_SEPARATOR . 'app');
}
