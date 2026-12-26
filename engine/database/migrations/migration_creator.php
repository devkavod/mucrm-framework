<?php

namespace MUCRM\engine\database\migrations;

use MUCRM\engine\core\config;

/**
 * Generates migration files (used by make:migration and make:model -m).
 */
final class migration_creator
{
    /**
     * Creates {Y_m_d_His}_{name}.php from the right template: create table,
     * alter table, or blank. The table is guessed from the name when omitted
     * (create_x_table, add_y_to_x, remove_y_from_x, update_x_table).
     *
     * @param string      $name   Migration name (converted to snake_case).
     * @param string|null $path   Destination folder; default: database/migrations.
     * @param string|null $table  Migration table.
     * @param bool        $create Use the "create table" template.
     * @return string Path of the created file.
     * @throws migrator_exception If the folder or the file cannot be created.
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
     * Path and contents of the migration, without writing anything (used by make:model -m,
     * which checks every file before creating any of them).
     *
     * @param bool $uuid The id of the new table is a uuid (model with has_uuids) instead of auto-increment.
     * @return array{0: string, 1: string} [absolute path, contents]
     */
    public function plan(string $name, ?string $path = null, ?string $table = null, bool $create = false, bool $uuid = false): array
    {
        $path = $path ?? base_path('database/migrations');
        $slug = $this->snake($name);
        $file = $path . DIRECTORY_SEPARATOR . self::timestamp() . '_' . $slug . '.php';

        // Another migration created in this same second: use the next one, so they run in the order
        // they were created (the table of customers before the table of orders).
        for ($second = 1; !is_file($file) && glob($path . DIRECTORY_SEPARATOR . self::timestamp($second - 1) . '_*.php'); $second++) {
            $file = $path . DIRECTORY_SEPARATOR . self::timestamp($second) . '_' . $slug . '.php';
        }

        $table ??= $this->guess_table($slug);

        if (!$create && $this->looks_like_create($slug)) {
            $create = true;
        }

        if ($create) {
            $stub = $this->stub_create($table ?? $slug, $uuid);
        } elseif ($table !== null) {
            $stub = $this->stub_table($table);
        } else {
            $stub = $this->stub_blank();
        }

        return [$file, $stub];
    }

    /**
     * Start of a migration's file name: date and time in the project's time zone. Every command
     * that creates migrations uses this method, because they run in the order of the names, and
     * a different time zone could put a new file before an older one.
     *
     * @param int $offset Seconds to add, for files created together that must keep their order.
     */
    public static function timestamp(int $offset = 0): string
    {
        \MUCRM\engine\console\generator::load_config();

        // The same rule used when the framework starts (autoload_runtime).
        $zone = config::get('system.timezone') ?: config::get('system.timestamp') ?: 'UTC';

        return (new \DateTimeImmutable('@' . (time() + $offset)))->setTimezone(new \DateTimeZone((string) $zone))->format('Y_m_d_His');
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

    private function stub_create(string $table, bool $uuid = false): string
    {
        $id = $uuid ? "\$table->uuid('id')->primary();" : '$table->id();';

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
            {$id}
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
