<?php

namespace MUCRM\Tests\support;

/**
 * Projeto MUCRM de verdade numa pasta temporária, para os testes que rodam o CLI
 * (php mucrm ...) e o servidor embutido em outro processo.
 *
 * Traz o que o skeleton traz para o motor subir: vendor/autoload.php (o do framework,
 * mais app/ no autoload), o arquivo mucrm, bootstrap/app.php, public/index.php e as pastas
 * de storage. O config e o app ficam com cada teste.
 */
final class temp_project
{
    /**
     * Cria a pasta com o básico e os arquivos do teste (caminho relativo => conteúdo).
     *
     * @param array<string, string> $files
     */
    public static function create(string $prefix, array $files = []): string
    {
        $root      = str_replace('\\', '/', sys_get_temp_dir()) . '/' . $prefix . bin2hex(random_bytes(4));
        $framework = str_replace('\\', '/', dirname(__DIR__, 2));

        $base = [
            // As constantes vêm antes: o Composer do framework acharia a raiz dele. O
            // bootstrap/app.php inclui este arquivo de novo (como o do Composer de verdade).
            'vendor/autoload.php' => <<<PHP
<?php
defined('MUCRM_ROOT') || define('MUCRM_ROOT', dirname(__DIR__));
defined('MUCRM_BASE_PATH') || define('MUCRM_BASE_PATH', str_replace('\\\\', '/', dirname(__DIR__)));
defined('MUCRM_APP_PATH') || define('MUCRM_APP_PATH', dirname(__DIR__) . '/app');

\$loader = require '{$framework}/vendor/autoload.php';
\$loader->addPsr4('MUCRM\\\\', __DIR__ . '/../app/');

return \$loader;
PHP,
            'mucrm' => <<<'PHP'
<?php

use MUCRM\engine\console\application;
use MUCRM\engine\console\output;
use MUCRM\engine\foundation\autoload_runtime;

$base = __DIR__;
chdir($base);

require $base . '/vendor/autoload.php';

$application = new application();

if ($application->requires_boot(application::command_name($argv))) {
    autoload_runtime::boot($base);
}

exit($application->run($argv, output::cli()));
PHP,
            'bootstrap/app.php' => <<<'PHP'
<?php

use MUCRM\engine\core\kernel;

require dirname(__DIR__) . '/vendor/autoload.php';

kernel::boot(dirname(__DIR__));

return kernel::class;
PHP,
            // Sessões numa pasta do projeto: um teste pode mexer no arquivo.
            'public/index.php' => <<<'PHP'
<?php

ini_set('session.save_path', dirname(__DIR__) . '/storage/sessions');
ob_start();

$app = require __DIR__ . '/../bootstrap/app.php';

$app::handle_request();
PHP,
        ];

        foreach ($base + $files as $relative => $contents) {
            self::write($root, $relative, $contents);
        }

        foreach (['storage/logs', 'storage/sessions', 'storage/framework/cache', 'app/http/data'] as $dir) {
            is_dir($root . '/' . $dir) || mkdir($root . '/' . $dir, 0777, true);
        }

        return $root;
    }

    /**
     * Migrations das tabelas da fila (queue_jobs e queue_failed_jobs), como as do skeleton.
     *
     * @return array<string, string>
     */
    public static function queue_migrations(): array
    {
        return [
            'database/migrations/2024_01_01_000002_create_queue_jobs_table.php' => <<<'PHP'
<?php

use MUCRM\engine\database\migrations\migration;
use MUCRM\engine\schema\blueprint;
use MUCRM\engine\schema\schema;

return new class extends migration
{
    public function up(): void
    {
        schema::create_if_not_exists('queue_jobs', function (blueprint $table) {
            $table->id();
            $table->string('queue', 100)->default('default');
            $table->string('signature')->nullable()->unique();
            $table->long_text('payload');
            $table->integer('attempts')->default(0);
            $table->date_time('reserved_at')->nullable();
            $table->date_time('available_at');
            $table->date_time('created_at')->use_current();
            $table->long_text('last_error')->nullable();
            $table->index(['reserved_at', 'available_at']);
        });
    }

    public function down(): void
    {
        schema::drop_if_exists('queue_jobs');
    }
};
PHP,
            'database/migrations/2024_01_01_000003_create_queue_failed_jobs_table.php' => <<<'PHP'
<?php

use MUCRM\engine\database\migrations\migration;
use MUCRM\engine\schema\blueprint;
use MUCRM\engine\schema\schema;

return new class extends migration
{
    public function up(): void
    {
        schema::create_if_not_exists('queue_failed_jobs', function (blueprint $table) {
            $table->id();
            $table->string('queue', 100);
            $table->long_text('payload');
            $table->long_text('exception');
            $table->date_time('failed_at');
        });
    }

    public function down(): void
    {
        schema::drop_if_exists('queue_failed_jobs');
    }
};
PHP,
        ];
    }

    public static function write(string $root, string $relative, string $contents): void
    {
        $path = $root . '/' . $relative;

        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }

        file_put_contents($path, $contents);
    }

    /**
     * php mucrm {args} na pasta do projeto, em outro processo.
     *
     * @param list<string> $args
     * @return array{0: int, 1: string, 2: string} código, saída normal, saída de erro
     */
    public static function cli(string $root, array $args): array
    {
        $command = array_merge([PHP_BINARY, $root . '/mucrm'], $args);
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, getenv());
        $out     = (string) stream_get_contents($pipes[1]);
        $err     = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $out, $err];
    }

    /**
     * vendor/bin/phpunit do projeto, em outro processo: o PHPUnit do framework, mas com a
     * raiz do projeto (as constantes vêm do vendor/autoload.php do projeto, antes do
     * Composer do framework).
     *
     * @param list<string> $args
     * @return array{0: int, 1: string, 2: string} código, saída normal, saída de erro
     */
    public static function phpunit(string $root, array $args = []): array
    {
        $framework = str_replace('\\', '/', dirname(__DIR__, 2));

        if (!is_file($root . '/vendor/bin/phpunit')) {
            self::write($root, 'vendor/bin/phpunit', <<<PHP
<?php
require dirname(__DIR__) . '/autoload.php';
require '{$framework}/vendor/phpunit/phpunit/phpunit';
PHP);
        }

        $command = array_merge([PHP_BINARY, $root . '/vendor/bin/phpunit', '--no-progress', '--colors=never'], $args);
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, getenv());
        $out     = (string) stream_get_contents($pipes[1]);
        $err     = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $out, $err];
    }

    /** Apaga a pasta (MUCRM_TEST_KEEP_PROJECT=1 deixa, para investigar uma falha). */
    public static function remove(string $root): void
    {
        if ($root === '' || getenv('MUCRM_TEST_KEEP_PROJECT')) {
            return;
        }

        self::remove_path($root);
    }

    private static function remove_path(string $path): void
    {
        if (is_file($path) || is_link($path)) {
            @unlink($path);

            return;
        }

        foreach (scandir($path) ?: [] as $item) {
            if ($item !== '.' && $item !== '..') {
                self::remove_path($path . '/' . $item);
            }
        }

        @rmdir($path);
    }
}
