<?php

namespace MUCRM\Tests\console;

use MUCRM\engine\console\{make_migration_command, make_model_command};
use MUCRM\engine\database\migrations\{migrator, migrator_exception};

/**
 * Migrations de módulo: make:migration --module=, make:model -m no módulo e o migrator
 * lendo database/migrations e app/modules/{modulo}/migrations juntos.
 */
class module_migrations_test extends console_case
{
    private const STUB = "<?php\nreturn new class extends \\MUCRM\\engine\\database\\migrations\\migration {\n"
        . "    public function up(): void {}\n    public function down(): void {}\n};\n";

    public function test_make_migration_in_module(): void
    {
        [$code, $output] = $this->run_command(make_migration_command::class, 'make:migration', '--create=mm_posts', '--module=mm_blog');

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('app/modules/mm_blog/migrations/', $output);

        $files = glob(base_path('app/modules/mm_blog/migrations') . '/*_create_mm_posts_table.php');
        $this->assertCount(1, $files);
        $this->assertStringContainsString("'mm_posts'", (string) file_get_contents($files[0]));
    }

    public function test_migrations_created_in_the_same_second_keep_their_order(): void
    {
        // "zebras" vem depois de "avisos" no alfabeto, mas foi criada antes.
        foreach (['zebras', 'mudas', 'avisos'] as $table) {
            [$code, $output] = $this->run_command(make_migration_command::class, 'make:migration', "--create={$table}", '--module=mm_order');
            $this->assertSame(0, $code, $output);
        }

        $files = array_map('basename', glob(base_path('app/modules/mm_order/migrations') . '/*.php'));
        sort($files);

        $this->assertStringEndsWith('_create_zebras_table.php', $files[0]);
        $this->assertStringEndsWith('_create_mudas_table.php', $files[1]);
        $this->assertStringEndsWith('_create_avisos_table.php', $files[2]);
    }

    public function test_make_migration_rejects_module_and_path(): void
    {
        [$code, $output] = $this->run_command(make_migration_command::class, 'make:migration', '--create=x', '--module=mm_blog', '--path=db');

        $this->assertSame(1, $code);
        $this->assertStringContainsString('not both', $output);

        [$code] = $this->run_command(make_migration_command::class, 'make:migration', '--create=x', '--module=mm/blog');
        $this->assertSame(1, $code);
    }

    public function test_module_model_migration_goes_to_module(): void
    {
        [$code, $output] = $this->run_command(make_model_command::class, 'make:model', 'mm_item', '--module=mm_shop', '-m');

        $this->assertSame(0, $code, $output);
        $this->assertCount(1, glob(base_path('app/modules/mm_shop/migrations') . '/*_create_mm_items_table.php'));

        // A forma com caminho também.
        [$code, $output] = $this->run_command(make_model_command::class, 'make:model', 'modules/mm_bank', 'mm_entry', '-m');

        $this->assertSame(0, $code, $output);
        $this->assertCount(1, glob(base_path('app/modules/mm_bank/migrations') . '/*_create_mm_entries_table.php'));

        // Sem módulo, continua em database/migrations.
        [$code, $output] = $this->run_command(make_model_command::class, 'make:model', 'mm_plain', '-m');

        $this->assertSame(0, $code, $output);
        $this->assertCount(1, glob(base_path('database/migrations') . '/*_create_mm_plains_table.php'));
    }

    public function test_migrator_reads_app_and_modules_in_date_order(): void
    {
        $this->put('database/migrations/2020_01_01_000002_mm_second.php', self::STUB);
        $this->put('app/modules/mm_b/migrations/2020_01_01_000003_mm_third.php', self::STUB);
        $this->put('app/modules/mm_a/migrations/2020_01_01_000001_mm_first.php', self::STUB);

        $names = array_map(
            static fn (string $file): string => pathinfo($file, PATHINFO_FILENAME),
            (new migrator())->migration_files()
        );

        $this->assertSame(
            ['2020_01_01_000001_mm_first', '2020_01_01_000002_mm_second', '2020_01_01_000003_mm_third'],
            array_values(array_filter($names, static fn (string $n): bool => str_contains($n, '_mm_')))
        );

        // Com uma pasta informada (--path=), só ela.
        $only = (new migrator(base_path('database/migrations')))->migration_files();
        $this->assertSame(['2020_01_01_000002_mm_second'], array_values(array_filter(
            array_map(static fn (string $f): string => pathinfo($f, PATHINFO_FILENAME), $only),
            static fn (string $n): bool => str_contains($n, '_mm_')
        )));

        $this->assertCount(1, (new migrator())->set_path(base_path('app/modules/mm_a/migrations'))->migration_files());
    }

    public function test_duplicate_names_are_an_error(): void
    {
        $this->put('database/migrations/2020_01_01_000009_mm_dup.php', self::STUB);
        $this->put('app/modules/mm_c/migrations/2020_01_01_000009_mm_dup.php', self::STUB);

        $this->expectException(migrator_exception::class);
        $this->expectExceptionMessage('2020_01_01_000009_mm_dup');

        (new migrator())->migration_files();
    }
}
