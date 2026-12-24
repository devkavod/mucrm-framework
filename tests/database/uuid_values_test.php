<?php

namespace MUCRM\Tests\database;

use MUCRM\engine\eloquent\builder;
use MUCRM\engine\eloquent\concerns\has_uuids;
use MUCRM\engine\eloquent\container;
use MUCRM\engine\eloquent\model;
use MUCRM\engine\support\str;
use MUCRM\Tests\support\fake_pdo;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * UUID passando pelo Query builder sem conversão: o texto enviado é o texto que
 * vai no binding e o texto que volta. Roda no SQLite fingindo cada driver; o
 * UNIQUEIDENTIFIER de verdade fica em sqlserver_uuid_live_test.
 */
class uuid_values_test extends TestCase
{
    public static function drivers(): array
    {
        return ['dblib' => ['dblib'], 'sqlsrv' => ['sqlsrv'], 'mysql' => ['mysql']];
    }

    protected function tearDown(): void
    {
        model::strict_mode(false);
    }

    public function test_is_uuid(): void
    {
        $this->assertTrue(str::is_uuid('6f9619ff-8b86-d011-b42d-00c04fc964ff'));
        $this->assertTrue(str::is_uuid('6F9619FF-8B86-D011-B42D-00C04FC964FF'));
        $this->assertTrue(str::is_uuid(str::uuid()));

        $this->assertFalse(str::is_uuid('6f9619ff8b86d011b42d00c04fc964ff'));
        $this->assertFalse(str::is_uuid('{6f9619ff-8b86-d011-b42d-00c04fc964ff}'));
        $this->assertFalse(str::is_uuid('6f9619ff-8b86-d011-b42d-00c04fc964fg'));
        $this->assertFalse(str::is_uuid(random_bytes(16)));
        $this->assertFalse(str::is_uuid(null));
        $this->assertFalse(str::is_uuid(123));
    }

    #[DataProvider('drivers')]
    public function test_insert_select_update_and_where_keep_the_uuid_text(string $driver): void
    {
        $pdo  = $this->seed($driver);
        $uuid = str::uuid();

        $this->owners($pdo)->insert(['id' => $uuid, 'name' => 'MariaLima']);

        $query = $this->owners($pdo)->where('id', $uuid);
        $this->assertSame([$uuid], $query->get_final_bindings());

        $row = $query->get()->first();
        $this->assertSame($uuid, $row->id);

        // O valor lido volta como parâmetro e encontra o mesmo registro.
        $this->assertTrue($this->owners($pdo)->where('id', $row->id)->update(['name' => 'Novo']));
        $this->assertSame('Novo', $this->owners($pdo)->where('id', $uuid)->get()->first()->name);

        // UPDATE da própria coluna UUID.
        $other = str::uuid();
        $this->owners($pdo)->where('id', $uuid)->update(['id' => $other]);
        $this->assertSame([$other], array_values($this->owners($pdo)->select('id')->get()->pluck('id')));
    }

    #[DataProvider('drivers')]
    public function test_join_and_where_in_on_uuid_columns(string $driver): void
    {
        $pdo = $this->seed($driver);
        [$a, $b] = [str::uuid(), str::uuid()];

        $this->owners($pdo)->insert(['id' => $a, 'name' => 'A']);
        $this->owners($pdo)->insert(['id' => $b, 'name' => 'B']);

        foreach ([[1, $a, 'mesa'], [2, $a, 'cadeira'], [3, $b, 'armário']] as [$id, $owner, $title]) {
            (new builder($pdo, 'uuid_items'))->insert(['id' => $id, 'owner_id' => $owner, 'title' => $title]);
        }

        $rows = (new builder($pdo, 'uuid_items'))
            ->select('uuid_items.title', 'uuid_owners.id as owner_uuid')
            ->join('uuid_owners', 'uuid_owners.id', '=', 'uuid_items.owner_id')
            ->where('uuid_owners.id', $a)
            ->order_by('uuid_items.id')
            ->get();

        $this->assertSame(['mesa', 'cadeira'], array_values($rows->pluck('title')));
        $this->assertSame([$a, $a], array_values($rows->pluck('owner_uuid')));

        $in = (new builder($pdo, 'uuid_items'))->where_in('owner_id', [$b])->get();
        $this->assertSame(['armário'], array_values($in->pluck('title')));
    }

    /**
     * O SQL Server devolve UNIQUEIDENTIFIER em maiúsculas. find() com o UUID em
     * minúsculas e o model salvo com o UUID do banco precisam cair na mesma
     * entrada do cache de memória, senão find() devolve o registro antigo.
     */
    public function test_model_cache_does_not_return_stale_data_when_uuid_case_differs(): void
    {
        $pdo   = $this->cache_seed();
        $upper = strtoupper(str::uuid());
        $pdo->exec("INSERT INTO uuid_orders VALUES ('{$upper}', 'Antigo')");

        $order = uuid_cache_order::find(strtolower($upper));
        $this->assertSame('Antigo', $order->name);

        $order->update(['name' => 'Novo']);

        $this->assertSame('Novo', uuid_cache_order::find(strtolower($upper))->name);
        $this->assertSame('Novo', uuid_cache_order::find($upper)->name);
    }

    public function test_model_cache_forgets_deleted_record_when_uuid_case_differs(): void
    {
        $pdo   = $this->cache_seed();
        $upper = strtoupper(str::uuid());
        $pdo->exec("INSERT INTO uuid_orders VALUES ('{$upper}', 'Pedido')");

        uuid_cache_order::find(strtolower($upper))->delete();

        $this->assertNull(uuid_cache_order::find(strtolower($upper)));
    }

    public function test_has_uuids_creates_and_finds_by_the_generated_key(): void
    {
        $this->cache_seed();

        $order = new uuid_cache_order(['name' => 'Novo pedido']);
        $order->save();

        $this->assertTrue(str::is_uuid($order->id));
        $this->assertSame('Novo pedido', uuid_cache_order::query()->find($order->id)->name);
    }

    private function seed(string $driver): fake_pdo
    {
        $pdo = new fake_pdo($driver);
        $pdo->exec('CREATE TABLE uuid_owners (id TEXT PRIMARY KEY, name TEXT)');
        $pdo->exec('CREATE TABLE uuid_items (id INTEGER PRIMARY KEY, owner_id TEXT, title TEXT)');

        return $pdo;
    }

    private function owners(fake_pdo $pdo): builder
    {
        return new builder($pdo, 'uuid_owners');
    }

    /**
     * Banco do model de cache. COLLATE NOCASE imita a comparação do UNIQUEIDENTIFIER
     * (pelo valor, sem diferenciar maiúsculas). MySQL porque first() usa LIMIT.
     */
    private function cache_seed(): fake_pdo
    {
        $pdo = new fake_pdo('mysql');
        container::set('db', $pdo);
        model::strict_mode(false);

        $pdo->exec('CREATE TABLE uuid_orders (id TEXT COLLATE NOCASE PRIMARY KEY, name TEXT)');

        return $pdo;
    }
}

/**
 * Model com chave UUID usado pelos testes de cache acima.
 */
class uuid_cache_order extends model
{
    use has_uuids;

    protected string $table = 'uuid_orders';
    protected bool $timestamps = false;
    protected array $guarded = [];
}
