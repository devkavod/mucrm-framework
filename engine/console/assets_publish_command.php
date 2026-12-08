<?php

namespace MUCRM\engine\console;

use MUCRM\engine\core\kernel;

/**
 * assets:publish — copia os assets de temas e módulos para dentro de public/.
 *
 *   php mucrm assets:publish
 *
 *   themes/{tema}/assets                → public/themes/{tema}/assets
 *   app/modules/{módulo}/views/assets   → public/modules/{módulo}/assets
 *
 * As URLs não mudam (/themes/{tema}/assets/..., /modules/{módulo}/assets/...): com a
 * cópia em public/, o servidor web entrega o arquivo direto, sem passar pelo PHP. Sem a
 * cópia, quem entrega é o asset_server. Use no deploy; durante o desenvolvimento não
 * precisa (e uma cópia esquecida esconde as mudanças: assets:clear apaga).
 *
 * Toda execução recria public/themes e public/modules do zero, para não sobrar arquivo
 * que já saiu do tema ou do módulo.
 */
final class assets_publish_command
{
    /**
     * @param list<string> $argv Argumentos no formato do CLI: [0 => 'mucrm', 1 => comando, 2.. => argumentos].
     */
    public function handle(array $argv, output $out): int
    {
        if (array_slice($argv, 2) !== []) {
            $out->error('Uso: php mucrm assets:publish');

            return 1;
        }

        assets_clear_command::remove_published();

        $copied = 0;

        foreach (self::sources() as $source => $target) {
            $copied += self::copy_directory($source, $target);
            $out->line('  ' . self::relative($source) . ' → ' . self::relative($target));
        }

        $out->line("assets publicados: {$copied} arquivos em public/themes e public/modules.");

        return 0;
    }

    /**
     * Pastas assets que existem, com o destino de cada uma em public/.
     *
     * @return array<string, string> origem => destino
     */
    public static function sources(): array
    {
        $map = [];

        foreach (glob(kernel::base_path('themes/*/assets'), GLOB_ONLYDIR) ?: [] as $folder) {
            $theme = basename(dirname($folder));

            if (preg_match('/^[A-Za-z0-9_\-]+$/', $theme)) {
                $map[$folder] = kernel::base_path('public/themes/' . $theme . '/assets');
            }
        }

        foreach (glob(kernel::base_path('app/modules/*/views/assets'), GLOB_ONLYDIR) ?: [] as $folder) {
            $module = basename(dirname($folder, 2));

            if (preg_match('/^[A-Za-z0-9_]+$/', $module)) {
                $map[$folder] = kernel::base_path('public/modules/' . $module . '/assets');
            }
        }

        return $map;
    }

    /** Copia só os arquivos de asset (as mesmas extensões que o asset_server entrega). */
    private static function copy_directory(string $source, string $target): int
    {
        $count = 0;
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ($items as $item) {
            if (!$item->isFile() || \MUCRM\engine\foundation\asset_server::type($item->getPathname()) === 'application/octet-stream') {
                continue;
            }

            $destination = $target . '/' . str_replace('\\', '/', substr($item->getPathname(), strlen($source) + 1));

            if (!is_dir(dirname($destination)) && !mkdir(dirname($destination), 0775, true) && !is_dir(dirname($destination))) {
                throw new \RuntimeException('não foi possível criar ' . self::relative(dirname($destination)));
            }

            if (!copy($item->getPathname(), $destination)) {
                throw new \RuntimeException('não foi possível copiar ' . self::relative($item->getPathname()));
            }

            $count++;
        }

        return $count;
    }

    private static function relative(string $path): string
    {
        $base = rtrim(str_replace('\\', '/', kernel::base_path()), '/') . '/';

        return str_replace($base, '', str_replace('\\', '/', $path));
    }
}
