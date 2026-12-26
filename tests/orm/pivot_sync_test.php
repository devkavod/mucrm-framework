<?php

namespace MUCRM\Tests\orm;

use MUCRM\engine\eloquent\model;
use MUCRM\Tests\support\any_database;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** sync(), toggle() e attach(): sem linhas repetidas, com atributos, tudo ou nada. */
class pivot_sync_test extends TestCase
{
    use any_database;

    private function seed(string $driver): pv_employee
    {
        $this->open($driver, 'pivot');
        $this->make_table('pv_employees', ['name VARCHAR(50)']);
        $this->make_table('pv_projects', ['name VARCHAR(50)']);
        $this->make_table('pv_employee_project', ['employee_id BIGINT NOT NULL', 'project_id BIGINT NOT NULL', 'role VARCHAR(20) NULL', 'UNIQUE (employee_id, project_id)']);
        $this->pdo->exec("INSERT INTO pv_employees (name) VALUES ('Ana'), ('Bia')");
        $this->pdo->exec("INSERT INTO pv_projects (name) VALUES ('Site'), ('App'), ('Loja')");

        return pv_employee::find(1);
    }

    private function links(): array
    {
        return $this->column("SELECT CONCAT(project_id, ':', COALESCE(role, '-')) FROM pv_employee_project WHERE employee_id = 1 ORDER BY project_id");
    }

    #[DataProvider('real_databases')]
    public function test_sync_with_attributes_and_repeated_ids(string $driver): void
    {
        $ana = $this->seed($driver);

        // Id repetido (e em texto): uma linha só.
        $result = $ana->projects()->sync([1, '1', 2]);
        $this->assertSame(['1:-', '2:-'], $this->links());
        $this->assertCount(2, $result['attached']);

        $result = $ana->projects()->sync([2 => ['role' => 'chefe'], 3 => ['role' => 'dev']]);
        $this->assertSame(['2:chefe', '3:dev'], $this->links());
        $this->assertSame([3], array_map('intval', $result['attached']));
        $this->assertSame([1], array_map('intval', $result['detached']));
        $this->assertSame([2], array_map('intval', $result['updated']));

        $ana->projects()->toggle([3, 3, 1]);
        $this->assertSame(['1:-', '2:chefe'], $this->links());

        $loaded = $ana->projects()->with_pivot('role')->order_by('pv_projects.id')->get()->get_items();
        $this->assertSame(['Site', 'App'], array_map(static fn ($p) => $p->name, $loaded));
        $this->assertSame([null, 'chefe'], array_map(static fn ($p) => $p->pivot->role, $loaded));
    }

    #[DataProvider('real_databases')]
    public function test_a_failure_in_the_middle_changes_nothing(string $driver): void
    {
        $ana = $this->seed($driver);
        $ana->projects()->attach(1, ['role' => 'dev']);

        try {
            // O texto não cabe na coluna: antes o projeto 1 já tinha saído.
            $ana->projects()->sync([2 => ['role' => 'dev'], 3 => ['role' => str_repeat('x', 50)]]);
            $this->fail('devia falhar');
        } catch (\PDOException) {
        }

        $this->assertSame(['1:dev'], $this->links());
    }

    #[DataProvider('real_databases')]
    public function test_create_saves_the_record_and_the_link(string $driver): void
    {
        $ana  = $this->seed($driver);
        $novo = $ana->projects()->create(['name' => 'Portal'], ['role' => 'dev']);

        $this->assertInstanceOf(pv_project::class, $novo);
        $this->assertSame([$novo->id . ':dev'], $this->links());

        // O vínculo falha (a coluna não existe): o projeto também não fica gravado.
        try {
            $ana->projects()->create(['name' => 'Sobra'], ['nao_existe' => 1]);
            $this->fail('devia falhar');
        } catch (\PHPUnit\Framework\AssertionFailedError $e) {
            throw $e;
        } catch (\Throwable) {
            $this->assertSame([], $this->column("SELECT name FROM pv_projects WHERE name = 'Sobra'"));
        }
    }

    public function test_create_links_on_the_fake_database(): void
    {
        $ana = $this->seed('fake');
        $ana->projects()->create(['name' => 'Portal'], ['role' => 'dev']);

        $this->assertSame(['4'], $this->column('SELECT project_id FROM pv_employee_project'));
    }

    public function test_repeated_ids_on_the_fake_database(): void
    {
        $ana = $this->seed('fake');
        $ana->projects()->sync([1, '1', 2]);
        $ana->projects()->toggle([2, 2]);

        $this->assertSame(['1'], $this->column('SELECT project_id FROM pv_employee_project'));
    }
}

class pv_employee extends model
{
    protected string $table = 'pv_employees';
    protected bool $timestamps = false;

    public function projects()
    {
        return $this->belongs_to_many(pv_project::class, 'pv_employee_project', 'employee_id', 'project_id');
    }
}

class pv_project extends model
{
    protected string $table = 'pv_projects';
    protected $fillable = ['name'];
    protected bool $timestamps = false;
}
