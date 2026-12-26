<?php

namespace MUCRM\engine\console;

use MUCRM\engine\core\kernel;

/**
 * storage:prepare — makes the storage folder writable for PHP (cache, logs, migrate.lock).
 *
 *   php mucrm storage:prepare
 *
 * Creates the folders the framework writes to (storage/app, storage/framework/cache and storage/logs) and
 * applies 775 to folders and 664 to files, only inside storage. The skeleton runs this
 * command itself on composer create-project and composer install (deploy).
 *
 * 775/664 let the owner and the group write: on Linux, the deploy user and the web
 * server user (www-data, nginx...) need to be in the same group as the folder. It never uses 777.
 * On Windows these permissions do not exist: the command runs and changes almost nothing.
 */
final class storage_prepare_command
{
    /** Folders the framework writes to. Creating storage/framework/cache also creates storage/framework. */
    private const DIRECTORIES = ['storage/app', 'storage/framework/cache', 'storage/logs'];

    private const DIRECTORY_MODE = 0775;
    private const FILE_MODE      = 0664;

    /**
     * Runs the command and returns the exit code: 0 when all went well.
     *
     * @param list<string> $argv CLI-style arguments: [0 => 'mucrm', 1 => command, 2.. => arguments].
     */
    public function handle(array $argv, output $out): int
    {
        if (array_slice($argv, 2) !== []) {
            $out->error('Usage: php mucrm storage:prepare');

            return 1;
        }

        $storage = kernel::base_path('storage');

        foreach (self::DIRECTORIES as $directory) {
            $path = kernel::base_path($directory);

            if (!is_dir($path) && !@mkdir($path, self::DIRECTORY_MODE, true) && !is_dir($path)) {
                $out->error("ERROR: could not create {$directory} (check the write permission).");

                return 1;
            }
        }

        // storage and everything inside it, except symbolic links: they point outside, and chmod
        // would change the other folder.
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

        // mkdir() takes away the permissions the system says (umask; often 775 becomes 755), so chmod
        // sets 775 and 664 afterwards.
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

        $out->line("storage ready: {$directories} folders (775) and {$files} files (664).");

        // Files of another user cannot be changed. Warn, but do not stop composer install: the owner
        // of the files, or root, fixes it with chown/chmod.
        if ($failed !== []) {
            $out->error('Warning: could not change the permission of ' . count($failed) . ' item(s), owned by another user:');

            foreach (array_slice($failed, 0, 10) as $path) {
                $out->error("  {$path}");
            }

            $out->error('Run it as the file owner, or fix the owner: sudo chown -R $USER:www-data storage');
        }

        return 0;
    }
}
