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
    ];

    /**
     * @param list<string> $argv Argumentos no formato do CLI: [0 => 'mucrm', 1 => comando, 2.. => argumentos].
     */
    public function handle(array $argv, output $out): int
    {
        $command = (string) ($argv[1] ?? '');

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
}
