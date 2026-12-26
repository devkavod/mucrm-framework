<?php

namespace MUCRM\Tests\database;

use MUCRM\engine\console\make_model_command;
use MUCRM\engine\console\output;
use MUCRM\engine\database\migrations\migrator;
use MUCRM\Tests\support\live_database;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * make:model -m nos três bancos: o model gerado grava e lê na tabela da migration gerada,
 * com o id numérico (padrão) e com --uuid.
 *
 * Precisa de MUCRM_TEST_{MYSQL,PGSQL,SQLSRV}_DSN; cada teste cria e apaga o próprio banco.
 */
class make_model_live_test extends TestCase
{
    use live_database;

    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        $this->live_drop();
        array_map('unlink', $this->files);
        parent::tearDown();
    }

    #[DataProvider('live_drivers')]
    public function test_generated_model_saves_in_the_generated_table(string $driver): void
    {
        $this->live_connect($driver, 'mkmodel');

        foreach (['uuid' => ['--uuid'], 'number' => []] as $kind => $options) {
            $name = "mk_{$driver}_{$kind}";
            $out  = output::buffer();
            $code = (new make_model_command())->handle(['mucrm', 'make:model', $name, '-m', ...$options], $out);
            $this->assertSame(0, $code, implode("\n", array_column($out->lines(), 'text')));

            $model         = base_path("app/shared/models/{$name}.php");
            $migration     = glob(base_path("database/migrations/*_create_{$name}s_table.php"))[0];
            $this->files[] = $model;
            $this->files[] = $migration;

            (new migrator())->run([$migration]);
            require_once $model;

            $class  = "MUCRM\\shared\\models\\{$name}";
            $first  = $class::create([]);
            $second = $class::create([]);

            if ($kind === 'uuid') {
                $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f-]{27}$/i', (string) $first->id);
            } else {
                $this->assertGreaterThan((int) $first->id, (int) $second->id);
            }

            $this->assertNotSame((string) $first->id, (string) $second->id);
            $this->assertSame(strtolower((string) $first->id), strtolower((string) $class::find($first->id)->id));
        }
    }
}
