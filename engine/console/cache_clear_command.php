<?php

namespace MUCRM\engine\console;

/**
 * cache:clear — remove o cache de views e o cache do framework (incluindo
 * subpastas de namespace: storage/framework/cache/{namespace}/*.cache).
 *
 * Não depende do engine inicializado (usa kernel::base_path(), que lê MUCRM_BASE_PATH
 * definido pelo autoload do projeto), para funcionar mesmo com configuração indisponível.
 * Chaves Redis (driver redis) não são apagadas aqui: usam TTL ou redis-cli.
 */
final class cache_clear_command
{
    /**
     * @param list<string> $argv Argumentos no formato do CLI: [0 => 'mucrm', 1 => comando, 2.. => argumentos].
     * @param output       $out  Saída do comando (terminal ou buffer).
     * @return int Código de saída: 0 em caso de sucesso.
     */
    public function handle(array $argv, output $out): int
    {
        // kernel::base_path() usa MUCRM_BASE_PATH quando definido e, sem ele, MUCRM_ROOT/CWD.
        $base = rtrim(str_replace('\\', '/', \MUCRM\engine\core\kernel::base_path()), '/');

        foreach (glob($base . '/storage/cache/views/*.php') ?: [] as $file) {
            @unlink($file);
        }

        $frameworkCache = $base . '/storage/framework/cache';

        if (is_dir($frameworkCache)) {
            $this->clear_tree($frameworkCache);
        }

        $out->line('Cache limpo.');

        return 0;
    }

    /**
     * Apaga *.cache e *.php em toda a árvore; remove pastas de namespace vazias.
     * Mantém a pasta raiz storage/framework/cache.
     */
    private function clear_tree(string $root): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $node) {
            $path = $node->getPathname();

            if ($node->isFile()) {
                $name = $node->getFilename();

                if (str_ends_with($name, '.cache') || str_ends_with($name, '.php')) {
                    @unlink($path);
                }

                continue;
            }

            if ($node->isDir() && realpath($path) !== realpath($root)) {
                @rmdir($path);
            }
        }
    }
}
