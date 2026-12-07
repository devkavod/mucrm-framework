<?php

namespace MUCRM\engine\database\migrations;

/**
 * Gera arquivos de migration (usado por make:migration e make:model -m).
 */
final class migration_creator
{
    /**
     * Cria o arquivo {Y_m_d_His}_{nome}.php com o esqueleto adequado: criação de tabela,
     * alteração de tabela ou vazio. A tabela é deduzida do nome quando não informada
     * (create_x_table, add_y_to_x, remove_y_from_x, update_x_table).
     *
     * @param string      $name   Nome da migration (convertido para snake_case).
     * @param string|null $path   Pasta de destino; padrão: database/migrations.
     * @param string|null $table  Tabela da migration.
     * @param bool        $create Gera o esqueleto de criação de tabela.
     * @return string Caminho do arquivo criado.
     * @throws migrator_exception Se a pasta ou o arquivo não puderem ser criados.
     */
    public function create(string $name, ?string $path = null, ?string $table = null, bool $create = false): string
    {
        [$file, $stub] = $this->plan($name, $path, $table, $create);
        $path          = dirname($file);

        if (!is_dir($path) && !mkdir($path, 0775, true) && !is_dir($path)) {
            throw new migrator_exception("Não foi possível criar o diretório [{$path}].");
        }

        if (is_file($file)) {
            throw new migrator_exception("A migration [{$file}] já existe.");
        }

        if (file_put_contents($file, $stub) === false) {
            throw new migrator_exception("Não foi possível gravar [{$file}].");
        }

        return $file;
    }

    /**
     * Caminho e conteúdo da migration, sem gravar nada (usado por make:model -m, que
     * confere todos os arquivos antes de criar qualquer um).
     *
     * @return array{0: string, 1: string} [caminho absoluto, conteúdo]
     */
    public function plan(string $name, ?string $path = null, ?string $table = null, bool $create = false): array
    {
        $path = $path ?? base_path('database/migrations');
        $slug = $this->snake($name);
        $file = $path . DIRECTORY_SEPARATOR . date('Y_m_d_His') . '_' . $slug . '.php';

        $table ??= $this->guess_table($slug);

        if (!$create && $this->looks_like_create($slug)) {
            $create = true;
        }

        if ($create) {
            $stub = $this->stub_create($table ?? $slug);
        } elseif ($table !== null) {
            $stub = $this->stub_table($table);
        } else {
            $stub = $this->stub_blank();
        }

        return [$file, $stub];
    }

    private function snake(string $value): string
    {
        $value = preg_replace('/([a-z])([A-Z])/', '$1_$2', $value) ?? $value;
        $value = strtolower((string) preg_replace('/[^A-Za-z0-9]+/', '_', $value));

        return trim($value, '_');
    }

    private function looks_like_create(string $slug): bool
    {
        return preg_match('/^create_.+_table$/', $slug) === 1
            || preg_match('/^create_/', $slug) === 1;
    }

    private function guess_table(string $slug): ?string
    {
        if (preg_match('/^create_(.+)_table$/', $slug, $match)) {
            return $match[1];
        }

        if (preg_match('/^add_.+_to_(.+)_table$/', $slug, $match)) {
            return $match[1];
        }

        if (preg_match('/^add_.+_to_(.+)$/', $slug, $match)) {
            return $match[1];
        }

        if (preg_match('/^(?:remove|drop)_.+_from_(.+)_table$/', $slug, $match)) {
            return $match[1];
        }

        if (preg_match('/^(?:remove|drop)_.+_from_(.+)$/', $slug, $match)) {
            return $match[1];
        }

        if (preg_match('/^update_(.+)_table$/', $slug, $match)) {
            return $match[1];
        }

        return null;
    }

    private function stub_blank(): string
    {
        return <<<'PHP'
<?php

use MUCRM\engine\database\migrations\migration;
use MUCRM\engine\schema\blueprint;
use MUCRM\engine\schema\schema;

return new class extends migration
{
    public function up(): void
    {
        //
    }

    public function down(): void
    {
        //
    }
};

PHP;
    }

    private function stub_create(string $table): string
    {
        return <<<PHP
<?php

use MUCRM\\engine\\database\\migrations\\migration;
use MUCRM\\engine\\schema\\blueprint;
use MUCRM\\engine\\schema\\schema;

return new class extends migration
{
    public function up(): void
    {
        schema::create('{$table}', function (blueprint \$table) {
            \$table->id();
            \$table->timestamps();
        });
    }

    public function down(): void
    {
        schema::drop_if_exists('{$table}');
    }
};

PHP;
    }

    private function stub_table(string $table): string
    {
        return <<<PHP
<?php

use MUCRM\\engine\\database\\migrations\\migration;
use MUCRM\\engine\\schema\\blueprint;
use MUCRM\\engine\\schema\\schema;

return new class extends migration
{
    public function up(): void
    {
        schema::table('{$table}', function (blueprint \$table) {
            //
        });
    }

    public function down(): void
    {
        schema::table('{$table}', function (blueprint \$table) {
            //
        });
    }
};

PHP;
    }
}
