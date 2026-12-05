<?php

namespace MUCRM\engine\support\config;

/**
 * Class config
 *
 * Gerencia as configurações globais da aplicação MUCRM.
 * Suporta acesso a arrays aninhados e arquivos em subpastas
 * utilizando a sintaxe de ponto (Dot Notation).
 *
 * Exemplo: config/novapasta/arquivo.php → config::get('novapasta.arquivo.chave')
 *
 * @package App\mucrm\engine\support\config
 */
class config
{
    /**
     * Repositório central de chaves e valores de configuração.
     *
     * @var array
     */
    private static $settings = [];

    /**
     * Carrega recursivamente todos os arquivos PHP de configuração.
     *
     * Arquivos na raiz viram a chave do filename (app.php → app).
     * Arquivos em subpastas usam notação ponto pelo caminho relativo
     * (novapasta/arquivo.php → novapasta.arquivo).
     *
     * @param string $root Caminho absoluto de config (ou raiz do projeto legado).
     *
     * @return self
     */
    public static function load($root)
    {
        $configPath = rtrim(str_replace(['\\'], '/', (string) $root), '/');

        // Aceita tanto o path da pasta config quanto a raiz do projeto
        if (!str_ends_with($configPath, '/config') && is_dir($configPath . '/config')) {
            $configPath .= '/config';
        }

        if (!is_dir($configPath)) {
            return new self();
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
            $key      = str_replace('/', '.', substr($relative, 0, -4)); // remove .php

            if ($key === '') {
                continue;
            }

            if (str_contains($key, '.')) {
                $nestedFiles[$key] = $absolute;
            } else {
                $rootFiles[$key] = $absolute;
            }
        }

        foreach ($rootFiles as $key => $absolute) {
            self::set($key, require $absolute);
        }

        foreach ($nestedFiles as $key => $absolute) {
            self::set($key, require $absolute);
        }

        return new self();
    }

    /**
     * Retorna o repositório completo de configurações (útil para cache de produção).
     *
     * @return array
     */
    public static function all(): array
    {
        return self::$settings;
    }

    /**
     * Define dinamicamente um valor de configuração.
     *
     * @param string $key Identificador da configuração.
     * @param mixed $value Valor a ser armazenado.
     *
     * @return void
     */
    public static function set($key, $value)
    {
        $keys   = explode('.', $key);
        $config = &self::$settings; // Usa referência para o array original

        foreach ($keys as $i => $innerKey) {
            // Se ainda não chegamos na última chave do ponto
            if ($i < count($keys) - 1) {
                if (!isset($config[$innerKey]) || !is_array($config[$innerKey])) {
                    $config[$innerKey] = [];
                }
                $config = &$config[$innerKey]; // Mergulha um nível
            } else {
                // Chegamos na chave final (ex: 'base_url'), define o valor
                $config[$innerKey] = $value;
            }
        }
    }

    /**
     * Recupera um valor de configuração.
     *
     * Aceita sintaxe de ponto para acessar sub-arrays.
     * Exemplo: config::get('database.sqlserver.host')
     *
     * @param string $key A chave da configuração (suporta dot notation).
     * @param mixed $default Valor de retorno caso a chave não seja encontrada.
     *
     * @return mixed
     */
    public static function get($key, $default = null)
    {
        if ($key === 'app.base_url') {
            return \MUCRM\engine\support\url_manager::get_base_url();
        }

        if ($key === 'app.domain') {
            return \MUCRM\engine\support\url_manager::get_domain();
        }

        if ($key === null || $key === '') {
            return self::$settings;
        }

        if (!str_contains($key, '.')) {
            return self::$settings[$key] ?? $default;
        }

        $parts = explode('.', $key);
        $data  = self::$settings;

        foreach ($parts as $part) {
            if (!is_array($data) || !array_key_exists($part, $data)) {
                return $default;
            }
            $data = $data[$part];
        }

        return $data;
    }
}
