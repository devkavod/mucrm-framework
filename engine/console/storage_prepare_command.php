<?php

namespace MUCRM\engine\console;

use MUCRM\engine\core\kernel;

/**
 * storage:prepare — deixa a pasta storage pronta para o PHP gravar (cache, logs, migrate.lock).
 *
 *   php mucrm storage:prepare
 *
 * Cria as pastas que o engine usa (storage/app, storage/framework/cache e storage/logs) e
 * aplica 775 nas pastas e 664 nos arquivos, só dentro de storage. O skeleton roda este
 * comando sozinho no composer create-project e no composer install (deploy).
 *
 * 775/664 deixam o dono e o grupo gravarem: no Linux, o usuário do deploy e o do servidor
 * web (www-data, nginx...) precisam estar no mesmo grupo da pasta. Nunca usa 777.
 * No Windows o chmod só mexe no "somente leitura", então o comando roda sem efeito colateral.
 */
final class storage_prepare_command
{
    /** Pastas que o engine grava. storage/framework vem junto com storage/framework/cache. */
    private const DIRECTORIES = ['storage/app', 'storage/framework/cache', 'storage/logs'];

    private const DIRECTORY_MODE = 0775;
    private const FILE_MODE      = 0664;

    /**
     * @param list<string> $argv Argumentos no formato do CLI: [0 => 'mucrm', 1 => comando, 2.. => argumentos].
     */
    public function handle(array $argv, output $out): int
    {
        if (array_slice($argv, 2) !== []) {
            $out->error('Uso: php mucrm storage:prepare');

            return 1;
        }

        $storage = kernel::base_path('storage');

        foreach (self::DIRECTORIES as $directory) {
            $path = kernel::base_path($directory);

            if (!is_dir($path) && !@mkdir($path, self::DIRECTORY_MODE, true) && !is_dir($path)) {
                $out->error("ERRO: não foi possível criar {$directory} (verifique a permissão de escrita).");

                return 1;
            }
        }

        // A própria storage e tudo dentro dela. Links simbólicos ficam de fora: apontam para
        // fora de storage, e o chmod mudaria o destino.
        $paths = [$storage];
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($storage, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ($items as $item) {
            if (!$item->isLink()) {
                $paths[] = $item->getPathname();
            }
        }

        // O mkdir respeita o umask do sistema (022 deixa 755): o chmod garante o 775 e o 664.
        $directories = 0;
        $files       = 0;
        $failed      = [];

        foreach ($paths as $path) {
            $isDirectory = is_dir($path);

            if (!@chmod($path, $isDirectory ? self::DIRECTORY_MODE : self::FILE_MODE)) {
                $failed[] = substr($path, strlen(kernel::base_path()) + 1);
            } elseif ($isDirectory) {
                $directories++;
            } else {
                $files++;
            }
        }

        $out->line("storage pronta: {$directories} pastas (775) e {$files} arquivos (664).");

        // Sem permissão para mudar (arquivo de outro usuário): avisa, mas não interrompe o
        // composer install. O dono do arquivo, ou o root, acerta com chown/chmod.
        if ($failed !== []) {
            $out->error('Aviso: não deu para mudar a permissão de ' . count($failed) . ' item(ns), de outro usuário:');

            foreach (array_slice($failed, 0, 10) as $path) {
                $out->error("  {$path}");
            }

            $out->error('Rode como o dono dos arquivos, ou acerte o dono: sudo chown -R $USER:www-data storage');
        }

        return 0;
    }
}
