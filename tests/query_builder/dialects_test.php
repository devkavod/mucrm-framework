<?php

namespace MUCRM\Tests\query_builder;

use MUCRM\engine\core\config;
use MUCRM\engine\database\connection;
use MUCRM\engine\database\connection_proxy;
use MUCRM\Tests\support\any_database;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A mesma consulta dá o mesmo resultado em todos os bancos (ou um erro claro). */
class dialects_test extends TestCase
{
    use any_database;

    private connection_proxy $db;

    private function seed(string $driver): void
    {
        $this->db = $this->open($driver, 'dialect');
        $bool     = ['pgsql' => 'BOOLEAN', 'sqlsrv' => 'BIT', 'dblib' => 'BIT'][$driver] ?? 'TINYINT';

        $this->make_table('dl_clients', ['name VARCHAR(50)']);
        $this->make_table('dl_products', ['name VARCHAR(50)', "active {$bool} NOT NULL", 'client_id BIGINT', 'price DECIMAL(20, 4) NOT NULL']);
        $this->make_table('dl_links', ['client_id BIGINT', 'product_id BIGINT'], false);

        $this->pdo->exec("INSERT INTO dl_clients (name) VALUES ('Acme'), ('Beta')");

        foreach (['Mesa', 'Cadeira', 'Sofá', 'Banco', 'Rack'] as $index => $name) {
            $this->db->table('dl_products')->insert(['name' => $name, 'active' => $index !== 1, 'client_id' => $index % 2 + 1, 'price' => 10 + $index]);
        }

        $this->pdo->exec('INSERT INTO dl_links (client_id, product_id) VALUES (1, 1), (1, 2), (2, 3)');
    }

    #[DataProvider('databases')]
    public function test_booleans(string $driver): void
    {
        $this->seed($driver);
        $products = fn () => $this->db->table('dl_products');

        $this->assertSame(4, $products()->where('active', true)->count());
        $this->assertSame('Cadeira', $products()->where('active', false)->first()->name);
        $this->assertSame(5, $products()->where_in('active', [true, false])->count());
        $this->assertSame(4, count($products()->where('active', '!=', false)->get()));

        $products()->where('id', 2)->update(['active' => true]);
        $products()->where('id', 3)->update(['active' => false]);
        $this->assertSame('Sofá', $products()->where('active', false)->first()->name);

        $products()->insert([['name' => 'Lote 1', 'active' => false, 'client_id' => 1, 'price' => 1], ['name' => 'Lote 2', 'active' => true, 'client_id' => 1, 'price' => 1]]);
        $this->assertSame(['Lote 1', 'Sofá'], $products()->where('active', false)->order_by('name')->get()->pluck('name'));
    }

    #[DataProvider('real_databases')]
    public function test_pagination_with_join_alias_and_expression(string $driver): void
    {
        $this->seed($driver);

        $page = $this->db->table('dl_products')
            ->join('dl_clients', 'dl_clients.id', '=', 'dl_products.client_id')
            ->select('dl_products.name', 'dl_clients.name as client')
            ->order_by('client')
            ->paginate(2, 2);
        $this->assertSame(5, $page->total);
        $this->assertSame([['Rack', 'Acme'], ['Cadeira', 'Beta']], array_map(static fn ($r) => [$r->name, $r->client], $page->items->get_items()));

        // Duas colunas com o mesmo nome: fica a última, em qualquer banco.
        $rows = $this->db->table('dl_products')
            ->join('dl_clients', 'dl_clients.id', '=', 'dl_products.client_id')
            ->select('dl_products.name', 'dl_clients.name')->order_by('dl_products.id')->limit(2)->offset(1)->get()->get_items();
        $this->assertSame(['Beta', 'Acme'], array_map(static fn ($r) => $r->name, $rows));

        $rows = $this->db->table('dl_products')
            ->join('dl_clients', 'dl_clients.id', '=', 'dl_products.client_id')
            ->select('dl_products.*')->order_by('dl_products.id')->limit(2)->offset(1)->get()->get_items();
        $this->assertSame(['Cadeira', 'Sofá'], array_map(static fn ($r) => $r->name, $rows));
        $this->assertFalse(property_exists($rows[0], '__row_num__'));

        // Ordena por um apelido calculado.
        $rows = $this->db->table('dl_products')->select('client_id')->select_raw('SUM(price) AS total')
            ->group_by('client_id')->order_by('total', 'DESC')->limit(1)->offset(1)->get()->get_items();
        $this->assertSame([2, 24.0], [(int) $rows[0]->client_id, (float) $rows[0]->total]);
    }

    #[DataProvider('databases')]
    public function test_limit_zero_and_offset_alone(string $driver): void
    {
        $this->seed($driver);
        $products = fn () => $this->db->table('dl_products')->order_by('id');

        $this->assertCount(0, $products()->limit(0)->get());
        $this->assertCount(0, $products()->limit(0)->offset(2)->get());
        $this->assertSame(['Banco', 'Rack'], $products()->offset(3)->get()->pluck('name'));

        // chunk_by_id() e lazy_by_id() respeitam limit() e offset().
        $names = [];

        foreach ($products()->offset(1)->limit(3)->lazy_by_id(2) as $row) {
            $names[] = $row->name;
        }

        $this->assertSame(['Cadeira', 'Sofá', 'Banco'], $names);
    }

    #[DataProvider('databases')]
    public function test_update_and_destroy_refuse_what_they_would_ignore(string $driver): void
    {
        $this->seed($driver);

        $calls = [
            fn ($q) => $q->limit(1)->update(['name' => 'X']),
            fn ($q) => $q->offset(1)->update(['name' => 'X']),
            fn ($q) => $q->limit(1)->destroy(),
            fn ($q) => $q->join('dl_clients', 'dl_clients.id', '=', 'dl_products.client_id')->destroy(),
            fn ($q) => $q->limit(1)->increment('price'),
        ];

        foreach ($calls as $index => $call) {
            try {
                $call($this->db->table('dl_products')->where('price', '>', 0));
                $this->fail("chamada {$index} devia falhar");
            } catch (\LogicException $e) {
                $this->assertStringContainsString('where_in', $e->getMessage());
            }
        }

        $this->assertSame(['Mesa', 'Cadeira', 'Sofá', 'Banco', 'Rack'], $this->column('SELECT name FROM dl_products ORDER BY id'));
    }

    #[DataProvider('databases')]
    public function test_decimal_increment(string $driver): void
    {
        $this->seed($driver);
        $row = fn () => $this->db->table('dl_products')->where('id', 1);

        $row()->increment('price', '10.50');
        $row()->increment('price', 0.25);
        $row()->decrement('price', '0.7500');
        $row()->increment('price', -5);
        $row()->increment('price');
        $this->assertSame(16.0, (float) $this->value('SELECT price FROM dl_products WHERE id = 1'));

        // Todos os dígitos de um float.
        $row()->update(['price' => 12345678901.2345]);
        $this->assertSame('1', $this->value('SELECT COUNT(*) FROM dl_products WHERE price = 12345678901.2345'));

        $this->expectException(\InvalidArgumentException::class);
        $row()->increment('price', '1; DROP TABLE dl_products');
    }

    #[DataProvider('real_databases')]
    public function test_table_without_id_and_total_of_a_join(string $driver): void
    {
        $this->seed($driver);

        $this->assertTrue($this->db->table('dl_links')->where('client_id', 1)->exists());
        $this->assertFalse($this->db->table('dl_links')->where('client_id', 9)->exists());

        $page = $this->db->table('dl_links')->order_by('product_id')->paginate(2, 2);
        $this->assertSame([3, [3]], [$page->total, array_map('intval', $page->items->pluck('product_id'))]);

        // O total é o número de linhas da consulta: a Acme aparece duas vezes.
        $join = fn () => $this->db->table('dl_clients')->join('dl_links', 'dl_links.client_id', '=', 'dl_clients.id');
        $page = $join()->select('dl_clients.name', 'dl_links.product_id')->paginate(10, 1);
        $this->assertSame([3, 3], [$page->total, count($page->items)]);
        // count() continua contando clientes diferentes.
        $this->assertSame(2, $join()->count());
    }

    #[DataProvider('databases')]
    public function test_long_lists(string $driver): void
    {
        $this->seed($driver);
        $ids   = range(1, 5000);
        $texts = array_map(static fn (int $i): string => "nome {$i}", $ids);

        $this->assertSame(5, $this->db->table('dl_products')->where_in('id', $ids)->count());
        $this->assertSame(0, $this->db->table('dl_products')->where_not_in('id', $ids)->count());
        $this->assertSame(['Mesa', 'Sofá'], $this->db->table('dl_products')
            ->where_in('name', [...$texts, "D'água", 'Mesa', 'Sofá', 'a?b', 'a:b', "\\' OR 1=1 --"])
            ->where('price', '>', 1)->order_by('id')->get()->pluck('name'));
    }

    #[DataProvider('real_databases')]
    public function test_json_column(string $driver): void
    {
        $this->db = $this->open($driver, 'dialect');
        $this->make_table('dl_settings', [['mysql' => 'data JSON', 'pgsql' => 'data JSONB'][$driver] ?? 'data NVARCHAR(MAX)']);

        foreach ([
            '{"city": "Recife", "address": {"zip-code": "50000"}, "age": 30, "vip": true, "tags": ["a", "b"], "price": 1.50}',
            '{"city": "Natal", "address": {"zip-code": "59000"}, "age": 9, "vip": false, "tags": ["b"], "price": 20}',
            '{"city": null, "age": "sem número"}',
        ] as $json) {
            $this->db->table('dl_settings')->insert(['data' => $json]);
        }

        $ids = fn (callable $filter): array => array_map('intval', $filter($this->db->table('dl_settings'))->order_by('id')->get()->pluck('id'));

        $this->assertSame([1], $ids(static fn ($q) => $q->where('data->city', 'Recife')));
        $this->assertSame([2], $ids(static fn ($q) => $q->where('data->city', '!=', 'Recife')));
        $this->assertSame([1], $ids(static fn ($q) => $q->where('data->address->zip-code', '50000')));
        $this->assertSame([1], $ids(static fn ($q) => $q->where('data->vip', true)));
        $this->assertSame([2], $ids(static fn ($q) => $q->where('data->vip', false)));
        $this->assertSame([2], $ids(static fn ($q) => $q->where('data->tags->0', 'b')));
        // Como número: 9 < 30 (como texto seria o contrário), e o que não é número não entra.
        $this->assertSame([2], $ids(static fn ($q) => $q->where('data->age', '<', 10)));
        $this->assertSame([1], $ids(static fn ($q) => $q->where('dl_settings.data->price', 1.5)));
        $this->assertSame([1, 2], $ids(static fn ($q) => $q->where('data->city', 'Natal')->or_where('data->age', 30)));
    }

    public function test_json_path_is_refused_where_it_does_not_work(): void
    {
        $this->seed('fake');

        foreach ([
            fn ($q) => $q->where_in('meta->a', [1]),
            fn ($q) => $q->order_by('meta->a'),
            fn ($q) => $q->select('meta->a'),
            fn ($q) => $q->where("meta->a' OR 1=1", 1),
            fn ($q) => $q->where('id', 1)->update(['meta->a' => 1]),
        ] as $index => $call) {
            try {
                $call($this->db->table('dl_products'));
                $this->fail("chamada {$index} devia falhar");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('JSON', $e->getMessage());
            }
        }
    }

    #[DataProvider('real_databases')]
    public function test_datetime_in_any_login_language(string $driver): void
    {
        $this->db = $this->open($driver, 'dialect');
        $this->make_table('dl_events', [($this->is_sql_server() ? 'at DATETIME' : ($driver === 'pgsql' ? 'at TIMESTAMP' : 'at DATETIME')) . ' NOT NULL']);

        if ($this->is_sql_server()) {
            $this->pdo->exec('SET LANGUAGE Portuguese');
        }

        $this->db->table('dl_events')->insert(['at' => new \DateTimeImmutable('2026-03-04 10:00:00')]);
        $this->db->table('dl_events')->insert(['at' => new \DateTimeImmutable('2026-12-25 10:00:00')]);

        $this->assertSame(1, $this->db->table('dl_events')->where('at', '>', new \DateTimeImmutable('2026-04-03 00:00:00'))->count());
        $this->assertSame(1, $this->db->table('dl_events')->where('at', '<=', new \DateTimeImmutable('2026-03-04 10:00:00'))->count());
        $this->assertSame(1, $this->db->table('dl_events')->where_date('at', '2026-12-25')->count());
    }

    public function test_upsert_keeps_binary_keys_apart(): void
    {
        $this->seed('fake');
        $this->pdo->exec('CREATE TABLE dl_blobs (id BLOB PRIMARY KEY, name TEXT)');

        // Fora do UTF-8 o json_encode() devolvia false para as duas, e só a última era gravada.
        try {
            $this->db->table('dl_blobs')->upsert([['id' => "\xff\x01", 'name' => 'a'], ['id' => "\xff\x02", 'name' => 'b']], ['id'], []);
        } catch (\PDOException) {
            // O SQLite não conhece ON DUPLICATE KEY: basta o comando montado.
        }

        $this->assertStringContainsString('(?, ?), (?, ?)', end($this->pdo->statements));
    }

    #[DataProvider('databases')]
    public function test_everything_works_with_metrics_on(string $driver): void
    {
        config::set('system.metrics.enabled', true);

        try {
            $this->seed($driver);
            $this->assertSame('Mesa', $this->db->table('dl_products')->where('id', 1)->first()->name);
            $this->assertSame(5, $this->db->table('dl_products')->count());
            $this->assertTrue($this->db->table('dl_products')->where('active', true)->exists());
            $this->assertSame(6, (int) $this->db->table('dl_products')->insert_get_id(['name' => 'Novo', 'active' => true, 'client_id' => 1, 'price' => 1]));
            $this->db->table('dl_products')->insert([['name' => 'L1', 'active' => true, 'client_id' => 1, 'price' => 1], ['name' => 'L2', 'active' => true, 'client_id' => 1, 'price' => 1]]);
            $this->assertSame(8, count($this->db->table('dl_products')->get()));
        } finally {
            config::set('system.metrics.enabled', false);
        }
    }
}
