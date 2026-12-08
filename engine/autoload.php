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
 * E o helper env(), que os arquivos de config/ usam para ler o .env.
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

if (!function_exists('env')) {
    /**
     * Variável do .env da raiz do projeto (ou do ambiente do servidor), para usar nos
     * arquivos de config/: 'host' => env('DB_HOST', '127.0.0.1').
     *
     * Fica aqui, e não no core/helpers.php, porque o config/system.php também é lido
     * antes do boot (geradores, key:generate, instaladores).
     */
    function env(string $key, mixed $default = null): mixed
    {
        return \MUCRM\engine\support\env::get($key, $default);
    }
}
