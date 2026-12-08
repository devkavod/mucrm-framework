<?php

namespace MUCRM\Tests\console;

use MUCRM\engine\console\{db_seed_command, make_seeder_command};
use MUCRM\engine\core\config;

/**
 * Seeders: make:seeder, db:seed (o database_seeder e --class=) e o call() entre seeders.
 * Os seeders de teste não usam banco: só anotam em $GLOBALS['sd_log'] que rodaram.
 */
class seeders_test extends console_case
{
    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['sd_log'] = [];
    }

    protected function tearDown(): void
    {
        config::set('system.environment', null);
        unset($GLOBALS['sd_log']);
        parent::tearDown();
    }

    /** Seeder em database/seeders que anota o próprio nome e chama os $calls. */
    private function seeder(string $class, array $calls = []): void
    {
        $call = $calls === [] ? '' : '$this->call([' . implode(', ', array_map(static fn ($c) => "{$c}::class", $calls)) . ']);';

        $this->put("database/seeders/{$class}.php", "<?php\nnamespace MUCRM\\database\\seeders;\n"
            . "use MUCRM\\engine\\database\\seeders\\seeder;\n"
            . "class {$class} extends seeder {\n"
            . "    public function run(): void { \$GLOBALS['sd_log'][] = '{$class}'; {$call} }\n"
            . "}\n");
    }

    public function test_make_seeder(): void
    {
        [$code, $output] = $this->run_command(make_seeder_command::class, 'make:seeder', 'sd_brand');

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('Rode com: php mucrm db:seed --class=sd_brand_seeder', $output);

        $contents = $this->read('database/seeders/sd_brand_seeder.php');
        $this->assertStringContainsString('namespace MUCRM\\database\\seeders;', $contents);
        $this->assertStringContainsString('class sd_brand_seeder extends seeder', $contents);

        exec('php -l ' . escapeshellarg(base_path('database/seeders/sd_brand_seeder.php')), $lint, $status);
        $this->assertSame(0, $status);
    }

    public function test_make_main_seeder(): void
    {
        [$code, $output] = $this->run_command(make_seeder_command::class, 'make:seeder', 'database_seeder');

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('$this->call([', $this->read('database/seeders/database_seeder.php'));
    }

    public function test_make_seeder_in_module(): void
    {
        [$code, $output] = $this->run_command(make_seeder_command::class, 'make:seeder', 'post', '--module=sd_blog');

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('db:seed --class="MUCRM\\modules\\sd_blog\\seeders\\post_seeder"', $output);
        $this->assertStringContainsString('namespace MUCRM\\modules\\sd_blog\\seeders;', $this->read('app/modules/sd_blog/seeders/post_seeder.php'));
    }

    public function test_db_seed_runs_database_seeder_and_its_calls_in_order(): void
    {
        $this->seeder('sd_first_seeder');
        $this->seeder('sd_second_seeder');
        $this->seeder('database_seeder', ['sd_first_seeder', 'sd_second_seeder']);

        [$code, $output] = $this->run_command(db_seed_command::class, 'db:seed');

        $this->assertSame(0, $code, $output);
        $this->assertSame(['database_seeder', 'sd_first_seeder', 'sd_second_seeder'], $GLOBALS['sd_log']);
        $this->assertStringContainsString('Seeding: sd_first_seeder', $output);
        $this->assertMatchesRegularExpression('/Seeded:  sd_second_seeder \(\d+ ms\)/', $output);
        $this->assertStringContainsString('Banco populado.', $output);
    }

    public function test_db_seed_with_class_runs_only_it(): void
    {
        $this->seeder('sd_only_seeder');

        [$code, $output] = $this->run_command(db_seed_command::class, 'db:seed', '--class=sd_only_seeder');

        $this->assertSame(0, $code, $output);
        $this->assertSame(['sd_only_seeder'], $GLOBALS['sd_log']);
    }

    public function test_db_seed_with_full_class_name(): void
    {
        $this->put('app/modules/sd_shop/seeders/sd_item_seeder.php', "<?php\nnamespace MUCRM\\modules\\sd_shop\\seeders;\n"
            . "class sd_item_seeder extends \\MUCRM\\engine\\database\\seeders\\seeder {\n"
            . "    public function run(): void { \$GLOBALS['sd_log'][] = 'item'; }\n"
            . "}\n");
        require_once base_path('app/modules/sd_shop/seeders/sd_item_seeder.php');

        [$code, $output] = $this->run_command(db_seed_command::class, 'db:seed', '--class=MUCRM\\modules\\sd_shop\\seeders\\sd_item_seeder');

        $this->assertSame(0, $code, $output);
        $this->assertSame(['item'], $GLOBALS['sd_log']);
        $this->assertStringContainsString('Seeding: MUCRM\\modules\\sd_shop\\seeders\\sd_item_seeder', $output);
    }

    public function test_db_seed_errors(): void
    {
        [$code, $output] = $this->run_command(db_seed_command::class, 'db:seed', '--class=sd_missing_seeder');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Seeder [MUCRM\\database\\seeders\\sd_missing_seeder] não encontrado.', $output);

        $this->put('database/seeders/sd_not_seeder.php', "<?php\nnamespace MUCRM\\database\\seeders;\nclass sd_not_seeder {}\n");
        [$code, $output] = $this->run_command(db_seed_command::class, 'db:seed', '--class=sd_not_seeder');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('precisa estender', $output);

        [$code, $output] = $this->run_command(db_seed_command::class, 'db:seed', '--seed');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Opção desconhecida: --seed', $output);
    }

    public function test_db_seed_needs_force_in_production(): void
    {
        config::set('system.environment', 'production');
        $this->seeder('sd_prod_seeder');

        [$code, $output] = $this->run_command(db_seed_command::class, 'db:seed', '--class=sd_prod_seeder');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('use --force', $output);
        $this->assertSame([], $GLOBALS['sd_log']);

        [$code] = $this->run_command(db_seed_command::class, 'db:seed', '--class=sd_prod_seeder', '--force');
        $this->assertSame(0, $code);
        $this->assertSame(['sd_prod_seeder'], $GLOBALS['sd_log']);
    }
}
