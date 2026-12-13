<?php

namespace MUCRM\engine\console;

use MUCRM\engine\core\kernel;

/**
 * publish:storage, publish:auth, publish:permissions e publish:security — criam no
 * projeto o arquivo que o framework já lê sozinho, com os valores padrão e comentários.
 *
 *   php mucrm publish:storage       → config/storage.php   (disco public, privado e S3)
 *   php mucrm publish:auth          → config/auth.php      (model do login e tokens da API)
 *   php mucrm publish:permissions   → app/permissions.php  (exemplos comentados)
 *   php mucrm publish:security      → config/security.php  (CSP, HSTS e cabeçalhos)
 *   php mucrm publish:audits        → database/migrations/{data}_create_audits_table.php
 *   php mucrm publish:roles         → database/migrations/{data}_create_roles_tables.php
 *
 * Sem esses arquivos tudo funciona com os mesmos padrões; publicar não muda o comportamento.
 * Nunca sobrescreve um arquivo que já existe. Não inicializa o engine.
 */
final class publish_file_command
{
    /** Comando => arquivo no projeto. O modelo fica em stubs/ com o mesmo caminho. */
    public const FILES = [
        'publish:storage'     => 'config/storage.php',
        'publish:auth'        => 'config/auth.php',
        'publish:permissions' => 'app/permissions.php',
        'publish:security'    => 'config/security.php',
        'publish:cors'        => 'config/cors.php',
        'publish:rate-limits' => 'app/http/rate_limits.php',
    ];

    /**
     * Comando => migration. O arquivo ganha a data de agora no nome (roda depois das
     * que o projeto já tem); o modelo fica em stubs/database/migrations/{nome}.php.
     * Não publica de novo se o projeto já tem uma migration com o mesmo nome.
     */
    public const MIGRATIONS = [
        'publish:audits' => 'create_audits_table',
        'publish:roles'  => 'create_roles_tables',
    ];

    /**
     * @param list<string> $argv Argumentos no formato do CLI: [0 => 'mucrm', 1 => comando, 2.. => argumentos].
     */
    public function handle(array $argv, output $out): int
    {
        $command = (string) ($argv[1] ?? '');

        if (isset(self::MIGRATIONS[$command])) {
            return $this->publish_migration($command, self::MIGRATIONS[$command], $out);
        }

        if (!isset(self::FILES[$command])) {
            $out->error('Comando desconhecido: ' . $command);

            return 1;
        }

        $relative = self::FILES[$command];
        $target   = kernel::base_path($relative);
        $stub     = dirname(__DIR__, 2) . '/stubs/' . $relative;

        try {
            scaffolding::write_files([$target => (string) file_get_contents($stub)]);
        } catch (\Throwable $e) {
            return scaffolding::fail($out, $e, static function (output $out) use ($command): void {
                $out->error('Uso: php mucrm ' . $command);
            });
        }

        $out->line('  criado   ' . $relative);

        return 0;
    }

    private function publish_migration(string $command, string $name, output $out): int
    {
        $dir      = kernel::base_path('database/migrations');
        $existing = glob($dir . '/*_' . $name . '.php') ?: [];

        if ($existing !== []) {
            $out->error('ERRO: o projeto já tem a migration: database/migrations/' . basename($existing[0]));
            $out->error('Uso: php mucrm ' . $command);

            return 1;
        }

        $relative = 'database/migrations/' . date('Y_m_d_His') . '_' . $name . '.php';
        $stub     = dirname(__DIR__, 2) . '/stubs/database/migrations/' . $name . '.php';

        try {
            scaffolding::write_files([kernel::base_path($relative) => (string) file_get_contents($stub)]);
        } catch (\Throwable $e) {
            return scaffolding::fail($out, $e, static function (output $out) use ($command): void {
                $out->error('Uso: php mucrm ' . $command);
            });
        }

        $out->line('  criado   ' . $relative);
        $out->line('  rode     php mucrm migrate');

        return 0;
    }
}
