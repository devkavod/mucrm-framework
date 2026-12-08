<?php

namespace MUCRM\engine\console;

use MUCRM\engine\database\seeders\seeder;

/**
 * db:seed — grava os dados dos seeders no banco.
 *
 *   php mucrm db:seed                        roda database/seeders/database_seeder.php
 *   php mucrm db:seed --class=brand_seeder   roda só esse seeder
 *   php mucrm db:seed --class="MUCRM\modules\blog\seeders\post_seeder"   seeder de módulo
 *   php mucrm migrate:refresh --seed         recria as tabelas e roda o database_seeder
 *
 * --force é obrigatório quando system.environment é production.
 */
final class db_seed_command
{
    /** Seeder rodado quando não se passa --class. */
    public const DEFAULT_SEEDER = 'database_seeder';

    /**
     * @param list<string> $argv Argumentos no formato do CLI: [0 => 'mucrm', 1 => comando, 2.. => argumentos].
     * @param output       $out  Saída do comando (terminal ou buffer).
     * @return int Código de saída: 0 em caso de sucesso.
     */
    public function handle(array $argv, output $out): int
    {
        $class = self::DEFAULT_SEEDER;
        $force = false;

        foreach (array_slice($argv, 2) as $arg) {
            if ($arg === '--force') {
                $force = true;
            } elseif (str_starts_with($arg, '--class=') && trim(substr($arg, 8)) !== '') {
                $class = trim(substr($arg, 8));
            } else {
                $out->error("Opção desconhecida: {$arg}");
                $out->error('Uso: php mucrm db:seed [--class=brand_seeder] [--force]');

                return 1;
            }
        }

        if (!$force && $this->is_production()) {
            $out->error('Ambiente de produção: use --force para continuar.');

            return 1;
        }

        return $this->seed($class, $out);
    }

    /**
     * Roda o seeder e mostra o progresso. Usado também pelo migrate --seed.
     *
     * @return int Código de saída: 0 em caso de sucesso.
     */
    public function seed(string $class, output $out): int
    {
        try {
            $note = static function (string $line) use ($out): void {
                $out->line($line);
            };

            seeder::make($class, $note)->execute();
        } catch (\Throwable $e) {
            $out->error('ERRO: ' . $e->getMessage());

            if ($class === self::DEFAULT_SEEDER && !is_file(base_path('database/seeders/database_seeder.php'))) {
                $out->error('Crie o seeder principal com: php mucrm make:seeder database_seeder');
            }

            return 1;
        }

        $out->line('Banco populado.');

        return 0;
    }

    private function is_production(): bool
    {
        $env = function_exists('config') ? (string) config('system.environment', 'local') : 'local';

        return strtolower($env) === 'production';
    }
}
