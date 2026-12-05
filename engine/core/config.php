<?php

namespace MUCRM\engine\core;

/**
 * Repositório de configuração lido pelo helper config().
 *
 * Cada arquivo de config/ vira uma chave em notação de ponto: config/system.php
 * é 'system' e config/webshop/options.php é 'webshop.options'.
 *
 *   config('system.environment');
 *   config('mail.port', 587);   // valor padrão quando a chave não existe
 *
 * O boot mantém este repositório sincronizado com support\config\config.
 */
final class config
{
    /** @var array<string, mixed> */
    private static array $items = [];

    /**
     * Recarrega as configurações. Arquivos da raiz são lidos antes dos de subpastas,
     * que são mesclados dentro deles.
     *
     * @param string $root Pasta config ou raiz do projeto que a contém.
     */
    public static function load(string $root): void
    {
        self::$items = [];

        $configPath = rtrim(str_replace('\\', '/', $root), '/');

        if (!str_ends_with($configPath, '/config') && is_dir($configPath . '/config')) {
            $configPath .= '/config';
        }

        if (!is_dir($configPath)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($configPath, \FilesystemIterator::SKIP_DOTS)
        );

        $rootFiles   = [];
        $nestedFiles = [];

        /** @var \SplFileInfo $file */
        foreach ($iterator as $file) {
            if (!$file->isFile() || strtolower($file->getExtension()) !== 'php') {
                continue;
            }

            $absolute = str_replace('\\', '/', $file->getPathname());
            $relative = ltrim(substr($absolute, strlen($configPath)), '/');
            $key      = str_replace('/', '.', substr($relative, 0, -4));

            if ($key === '') {
                continue;
            }

            if (str_contains($key, '.')) {
                $nestedFiles[$key] = $absolute;
            } else {
                $rootFiles[$key] = $absolute;
            }
        }

        // Raiz primeiro (webshop.php), depois subpastas (webshop/excellent_options.php)
        // para mergear dentro do array já existente — igual ao support/config.
        foreach ($rootFiles as $key => $absolute) {
            self::dot_set($key, require $absolute);
        }

        foreach ($nestedFiles as $key => $absolute) {
            self::dot_set($key, require $absolute);
        }
    }

    /**
     * Lê um valor pela notação de ponto. 'app.base_url' e 'app.domain' são
     * calculados pelo url_manager.
     *
     * @param string|null $key     Chave; null ou '' devolve todas as configurações.
     * @param mixed       $default Valor devolvido quando a chave não existe.
     */
    public static function get(?string $key = null, mixed $default = null): mixed
    {
        if ($key === 'app.base_url') {
            return \MUCRM\engine\support\url_manager::get_base_url();
        }

        if ($key === 'app.domain') {
            return \MUCRM\engine\support\url_manager::get_domain();
        }

        if ($key === null || $key === '') {
            return self::$items;
        }

        $segments = explode('.', $key);
        $current  = self::$items;

        foreach ($segments as $segment) {
            if (!is_array($current) || !array_key_exists($segment, $current)) {
                return $default;
            }

            $current = $current[$segment];
        }

        return $current;
    }

    /**
     * Define um valor em memória, sem gravar no arquivo.
     *
     * @param string $key   Chave em notação de ponto.
     * @param mixed  $value Valor.
     */
    public static function set(string $key, mixed $value): void
    {
        self::dot_set($key, $value);
    }

    /**
     * @return array<string, mixed> Todas as configurações carregadas.
     */
    public static function all(): array
    {
        return self::$items;
    }

    /**
     * Grava com notação ponto aninhada:
     * webshop/excellent_options.php → $items['webshop']['excellent_options']
     */
    private static function dot_set(string $key, mixed $value): void
    {
        $keys   = explode('.', $key);
        $config = &self::$items;

        foreach ($keys as $i => $innerKey) {
            if ($i < count($keys) - 1) {
                if (!isset($config[$innerKey]) || !is_array($config[$innerKey])) {
                    $config[$innerKey] = [];
                }

                $config = &$config[$innerKey];
                continue;
            }

            $config[$innerKey] = $value;
        }
    }
}
