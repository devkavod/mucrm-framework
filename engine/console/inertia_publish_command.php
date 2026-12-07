<?php

namespace MUCRM\engine\console;

use MUCRM\engine\core\kernel;

/**
 * inertia:publish — copia para o projeto um arquivo do Inertia que o framework já
 * usa com os valores padrão, para quem precisa mudar algo.
 *
 *   php mucrm inertia:publish --config           (config/inertia.php)
 *   php mucrm inertia:publish --config --force   (sobrescreve)
 *
 * Nada aqui é obrigatório: sem o arquivo, o framework usa os mesmos valores.
 */
final class inertia_publish_command
{
    /** @var array<string, array{0: string, 1: string}> opção => [stub, destino no projeto] */
    private const FILES = [
        '--config' => ['config/inertia.php', 'config/inertia.php'],
    ];

    /**
     * @param list<string> $argv Argumentos no formato do CLI: [0 => 'mucrm', 1 => comando, 2.. => argumentos].
     */
    public function handle(array $argv, output $out): int
    {
        $selected = [];
        $force    = false;

        foreach (array_slice($argv, 2) as $arg) {
            if ($arg === '--force') {
                $force = true;
            } elseif (isset(self::FILES[$arg])) {
                $selected[$arg] = self::FILES[$arg];
            } else {
                $out->error("ERRO: opção desconhecida: {$arg}");
                $this->usage($out);

                return 1;
            }
        }

        if ($selected === []) {
            $out->error('ERRO: diga o que publicar.');
            $this->usage($out);

            return 1;
        }

        foreach ($selected as [$stub, $target]) {
            $absolute = kernel::base_path($target);

            if (is_file($absolute) && !$force) {
                $out->line("  mantido  {$target} (já existe; use --force para sobrescrever)");

                continue;
            }

            $dir = dirname($absolute);

            if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
                throw new \RuntimeException("Não foi possível criar a pasta {$dir}.");
            }

            if (!copy(dirname(__DIR__, 2) . '/stubs/inertia/' . $stub, $absolute)) {
                throw new \RuntimeException("Não foi possível gravar {$target}.");
            }

            $out->line("  criado   {$target}");
        }

        return 0;
    }

    private function usage(output $out): void
    {
        $out->error('Uso:');
        $out->error('  php mucrm inertia:publish --config [--force]   config/inertia.php com os valores padrão');
    }
}
