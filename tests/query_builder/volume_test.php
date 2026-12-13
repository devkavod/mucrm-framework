<?php

namespace MUCRM\Tests\query_builder;

use InvalidArgumentException;
use MUCRM\engine\eloquent\builder;
use MUCRM\engine\eloquent\container;
use MUCRM\engine\eloquent\model;
use MUCRM\engine\eloquent\query\mysql_grammar;
use MUCRM\engine\eloquent\query\postgre_grammar;
use MUCRM\engine\eloquent\query\sql_server_grammar;
use MUCRM\Tests\support\fake_pdo;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Volume e gravação idempotente: insert em lote, upsert, chunk_by_id,
 * lazy_by_id, first_or_new, first_or_create e update_or_create.
 *
 * Executa no SQLite (fake_pdo). O upsert roda de verdade com a gramática do
 * PostgreSQL (o SQLite aceita ON CONFLICT ... DO UPDATE); o SQL do MySQL e do
 * SQL Server é conferido aqui e executado em tests/database/enterprise_live_test.php.
 */
class volume_test extends TestCase
{
    private fake_pdo $pdo;

    protected function tearDown(): void
    {
        model::strict_mode(false);
    }

    private function boot(string $driver = 'mysql'): fake_pdo
    {
        $this->pdo = new fake_pdo($driver);
        container::set('db', $this->pdo);

        $this->pdo->exec('CREATE TABLE customers (id INTEGER PRIMARY KEY, name TEXT, document TEXT UNIQUE, segment TEXT NULL, created_at TEXT NULL, updated_at TEXT NULL)');
        $this->pdo->exec('CREATE TABLE products (id INTEGER PRIMARY KEY, sku TEXT, name TEXT, price TEXT, stock INTEGER, created_at TEXT NULL, updated_at TEXT NULL)');
        $this->pdo->exec('CREATE UNIQUE INDEX products_sku ON products (sku)');
        $this->pdo->exec('CREATE TABLE ledger (id INTEGER PRIMARY KEY, account TEXT, amount INTEGER)');
        $this->pdo->reset_statements();

        return $this->pdo;
    }

    private function table(string $name): builder
    {
        return new builder($this->pdo, $name);
    }

    private function rows(int $count, int $start = 1): array
    {
        $rows = [];

        for ($i = $start; $i < $start + $count; $i++) {
            $rows[] = ['account' => 'C' . ($i % 7), 'amount' => $i, 'id' => $i];
        }

        return $rows;
    }

    private function scalar(string $sql): mixed
    {
        return $this->pdo->query($sql)->fetchColumn();
    }

    public static function bulk_drivers(): array
    {
        // [driver, linhas, comandos esperados]
        return [
            'mysql: 1000 linhas por comando'           => ['mysql', 2500, 3],
            'sqlsrv: 2000 parâmetros / 3 = 666 linhas' => ['sqlsrv', 2500, 4],
            'pgsql'                                    => ['pgsql', 1000, 1],
        ];
    }

    // ─── insert em lote ─────────────────────────────────────────────────────

    #[DataProvider('bulk_drivers')]
    public function test_bulk_insert_splits_by_parameter_limit(string $driver, int $rows, int $statements): void
    {
        $this->boot($driver);

        $this->assertTrue($this->table('ledger')->insert($this->rows($rows)));

        $this->assertSame($rows, (int) $this->scalar('SELECT COUNT(*) FROM ledger'));
        $this->assertSame($rows * ($rows + 1) / 2, (int) $this->scalar('SELECT SUM(amount) FROM ledger'));
        $this->assertCount($statements, $this->pdo->statements);
        $this->assertFalse($this->pdo->inTransaction());

        foreach ($this->pdo->statements as $sql) {
            $this->assertLessThanOrEqual($driver === 'sqlsrv' ? 2000 : 30000, substr_count($sql, '?'));
            $this->assertLessThanOrEqual(1000, substr_count($sql, '),') + 1);
        }
    }

    public function test_bulk_insert_sql_and_column_order(): void
    {
        $this->boot('sqlsrv');

        // Colunas em outra ordem na segunda linha: vão na ordem da primeira.
        $this->table('customers')->insert([
            ['name' => 'Acme', 'document' => '111'],
            ['document' => '222', 'name' => 'Beta'],
        ]);

        $this->assertSame('INSERT INTO [customers] ([name], [document]) VALUES (?, ?), (?, ?)', $this->pdo->statements[0]);
        $this->assertSame(
            [['Acme', '111'], ['Beta', '222']],
            $this->pdo->query('SELECT name, document FROM customers ORDER BY id')->fetchAll(\PDO::FETCH_NUM)
        );
    }

    public function test_single_row_insert_still_works(): void
    {
        $this->boot();

        $this->assertTrue($this->table('customers')->insert(['name' => 'Acme', 'document' => '1']));
        $this->assertSame('INSERT INTO `customers` (`name`, `document`) VALUES (?, ?)', $this->pdo->statements[0]);
        $this->assertTrue($this->table('customers')->insert([]));
        $this->assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM customers'));
    }

    public function test_bulk_insert_is_all_or_nothing(): void
    {
        $this->boot('sqlsrv');

        $rows   = $this->rows(1500);
        $rows[] = ['account' => 'X', 'amount' => 1, 'id' => 1400]; // id repetido no 3º comando

        try {
            $this->table('ledger')->insert($rows);
            $this->fail('id repetido deveria falhar');
        } catch (\PDOException) {
        }

        $this->assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM ledger'));
        $this->assertFalse($this->pdo->inTransaction());
    }

    public function test_bulk_insert_joins_open_transaction(): void
    {
        $this->boot('sqlsrv');

        $this->pdo->beginTransaction();
        $this->table('ledger')->insert($this->rows(1500));
        $this->assertTrue($this->pdo->inTransaction(), 'não pode fechar a transação de quem chamou');
        $this->pdo->rollBack();

        $this->assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM ledger'));
    }

    public function test_bulk_insert_validates_rows(): void
    {
        $this->boot();

        $cases = [
            'colunas diferentes' => [['name' => 'A', 'document' => '1'], ['name' => 'B']],
            'coluna a mais'      => [['name' => 'A'], ['name' => 'B', 'document' => '2']],
            'linha não é array'  => [['name' => 'A'], 'B'],
            'linha lista'        => [['A', '1'], ['B', '2']],
            'array como valor'   => [['name' => ['x']]],
            'objeto como valor'  => [['name' => new \stdClass()]],
        ];

        foreach ($cases as $label => $rows) {
            try {
                $this->table('customers')->insert($rows);
                $this->fail("deveria recusar: {$label}");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM customers'));
    }

    public function test_bulk_values_are_normalized(): void
    {
        $this->boot();
        $this->pdo->exec('CREATE TABLE raw_values (label, flag, happened_at, status)');

        $this->table('raw_values')->insert([
            ['label' => new volume_label('Acme'), 'flag' => true, 'happened_at' => new \DateTimeImmutable('2026-03-01 10:20:30'), 'status' => volume_status::paid],
            ['label' => 'Beta', 'flag' => false, 'happened_at' => null, 'status' => 'open'],
        ]);

        $this->assertSame(
            [['Acme', 1, '2026-03-01T10:20:30', 'paid'], ['Beta', 0, null, 'open']],
            $this->pdo->query('SELECT label, flag, happened_at, status FROM raw_values ORDER BY rowid')->fetchAll(\PDO::FETCH_NUM)
        );
    }

    public function test_sql_server_binds_bulk_values_as_text(): void
    {
        // Sem tipo na coluna o SQLite guarda o tipo que chegou.
        foreach (['mysql' => 'integer', 'sqlsrv' => 'text'] as $driver => $type) {
            $this->boot($driver);
            $this->pdo->exec('CREATE TABLE typed (value, maybe)');

            $this->table('typed')->insert([['value' => 10, 'maybe' => null], ['value' => 20, 'maybe' => null]]);

            $this->assertSame($type, $this->scalar('SELECT typeof(value) FROM typed LIMIT 1'), $driver);
            $this->assertSame('null', $this->scalar('SELECT typeof(maybe) FROM typed LIMIT 1'), $driver);
        }

        $this->boot('sqlsrv');
        $this->table('upsert_flags')->upsert([], 'id');
        $this->pdo->exec('CREATE TABLE flags (id, active)');
        $this->table('flags')->insert([['id' => 1, 'active' => true], ['id' => 2, 'active' => false]]);
        $this->assertSame([['1', '1'], ['2', '0']], $this->pdo->query('SELECT id, active FROM flags ORDER BY id')->fetchAll(\PDO::FETCH_NUM));
    }

    // ─── upsert ─────────────────────────────────────────────────────────────

    public function test_upsert_sql_of_each_database(): void
    {
        $columns = ['[sku]', '[name]', '[price]'];

        $this->assertSame(
            'MERGE [products] WITH (HOLDLOCK) AS [mucrm_target] USING (VALUES (?, ?, ?), (?, ?, ?)) AS [mucrm_source] ([sku], [name], [price])'
            . ' ON [mucrm_target].[sku] = [mucrm_source].[sku]'
            . ' WHEN MATCHED THEN UPDATE SET [mucrm_target].[name] = [mucrm_source].[name], [mucrm_target].[price] = [mucrm_source].[price]'
            . ' WHEN NOT MATCHED THEN INSERT ([sku], [name], [price]) VALUES ([mucrm_source].[sku], [mucrm_source].[name], [mucrm_source].[price]);',
            (new sql_server_grammar())->compile_upsert('[products]', $columns, 2, ['[sku]'], ['[name]', '[price]'])
        );

        $this->assertSame(
            'MERGE [products] WITH (HOLDLOCK) AS [mucrm_target] USING (VALUES (?, ?, ?)) AS [mucrm_source] ([sku], [name], [price])'
            . ' ON [mucrm_target].[sku] = [mucrm_source].[sku] AND [mucrm_target].[name] = [mucrm_source].[name]'
            . ' WHEN NOT MATCHED THEN INSERT ([sku], [name], [price]) VALUES ([mucrm_source].[sku], [mucrm_source].[name], [mucrm_source].[price]);',
            (new sql_server_grammar())->compile_upsert('[products]', $columns, 1, ['[sku]', '[name]'], [])
        );

        $mysql = ['`sku`', '`name`'];
        $this->assertSame(
            'INSERT INTO `products` (`sku`, `name`) VALUES (?, ?), (?, ?) ON DUPLICATE KEY UPDATE `name` = VALUES(`name`)',
            (new mysql_grammar())->compile_upsert('`products`', $mysql, 2, ['`sku`'], ['`name`'])
        );
        $this->assertSame(
            'INSERT INTO `products` (`sku`, `name`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `sku` = `sku`',
            (new mysql_grammar())->compile_upsert('`products`', $mysql, 1, ['`sku`'], [])
        );

        $pg = ['"sku"', '"name"'];
        $this->assertSame(
            'INSERT INTO "products" ("sku", "name") VALUES (?, ?) ON CONFLICT ("sku") DO UPDATE SET "name" = EXCLUDED."name"',
            (new postgre_grammar())->compile_upsert('"products"', $pg, 1, ['"sku"'], ['"name"'])
        );
        $this->assertSame(
            'INSERT INTO "products" ("sku", "name") VALUES (?, ?) ON CONFLICT ("sku") DO NOTHING',
            (new postgre_grammar())->compile_upsert('"products"', $pg, 1, ['"sku"'], [])
        );
    }

    public function test_upsert_inserts_then_updates_without_duplicating(): void
    {
        $this->boot('pgsql');

        $import = [
            ['sku' => 'CAD-01', 'name' => 'Cadeira', 'price' => '350.00', 'stock' => 10],
            ['sku' => 'MES-02', 'name' => 'Mesa', 'price' => '900.00', 'stock' => 3],
        ];

        $this->table('products')->upsert($import, ['sku'], ['name', 'price']);
        $this->table('products')->upsert($import, ['sku'], ['name', 'price']);
        $this->assertSame(2, (int) $this->scalar('SELECT COUNT(*) FROM products'));

        // Segunda importação: muda preço e estoque, entra um produto novo.
        $this->table('products')->upsert([
            ['sku' => 'CAD-01', 'name' => 'Cadeira gamer', 'price' => '399.90', 'stock' => 99],
            ['sku' => 'ARM-03', 'name' => 'Armário', 'price' => '1200.00', 'stock' => 1],
        ], 'sku', ['name', 'price']);

        $this->assertSame(
            [['ARM-03', 'Armário', '1200.00', 1], ['CAD-01', 'Cadeira gamer', '399.90', 10], ['MES-02', 'Mesa', '900.00', 3]],
            $this->pdo->query('SELECT sku, name, price, stock FROM products ORDER BY sku')->fetchAll(\PDO::FETCH_NUM),
            'stock fora de $update não muda'
        );
    }

    public function test_upsert_default_update_list_and_insert_only(): void
    {
        $this->boot('pgsql');

        $this->table('products')->upsert(['sku' => 'CAD-01', 'name' => 'Cadeira', 'price' => '1', 'stock' => 1], 'sku');
        $this->table('products')->upsert(['sku' => 'CAD-01', 'name' => 'Nova', 'price' => '2', 'stock' => 2], 'sku');
        $this->assertSame(['Nova', '2', 2], $this->pdo->query("SELECT name, price, stock FROM products")->fetch(\PDO::FETCH_NUM));

        // [] = só insere os novos; o existente fica como estava.
        $this->table('products')->upsert([
            ['sku' => 'CAD-01', 'name' => 'Ignorado', 'price' => '9', 'stock' => 9],
            ['sku' => 'MES-02', 'name' => 'Mesa', 'price' => '3', 'stock' => 3],
        ], 'sku', []);

        $this->assertSame([['CAD-01', 'Nova'], ['MES-02', 'Mesa']], $this->pdo->query('SELECT sku, name FROM products ORDER BY sku')->fetchAll(\PDO::FETCH_NUM));
        $this->assertStringEndsWith('DO NOTHING', end($this->pdo->statements));
    }

    public function test_upsert_collapses_repeated_keys_last_wins(): void
    {
        $this->boot('pgsql');

        $this->table('products')->upsert([
            ['sku' => 'CAD-01', 'name' => 'Primeira', 'price' => '1', 'stock' => 1],
            ['sku' => 'MES-02', 'name' => 'Mesa', 'price' => '2', 'stock' => 2],
            ['sku' => 'CAD-01', 'name' => 'Última', 'price' => '3', 'stock' => 3],
        ], 'sku');

        $this->assertSame([['CAD-01', 'Última'], ['MES-02', 'Mesa']], $this->pdo->query('SELECT sku, name FROM products ORDER BY sku')->fetchAll(\PDO::FETCH_NUM));
        $this->assertSame(2, substr_count(end($this->pdo->statements), '(?, ?, ?, ?)'));
    }

    public function test_repeated_big_import_does_not_duplicate(): void
    {
        $this->boot('pgsql');

        $rows = [];

        for ($i = 1; $i <= 2500; $i++) {
            $rows[] = ['sku' => sprintf('SKU-%05d', $i), 'name' => "Produto {$i}", 'price' => '10.00', 'stock' => $i];
        }

        $this->table('products')->upsert($rows, 'sku', ['name', 'price', 'stock']);
        $this->table('products')->upsert($rows, 'sku', ['name', 'price', 'stock']);

        $this->assertSame(2500, (int) $this->scalar('SELECT COUNT(*) FROM products'));
        $this->assertSame(2500 * 2501 / 2, (int) $this->scalar('SELECT SUM(stock) FROM products'));
        // 4 colunas: 1000 linhas por comando (cabe em 30000 parâmetros), 3 comandos por importação.
        $this->assertCount(6, $this->pdo->statements);
    }

    public function test_upsert_on_model_fills_timestamps(): void
    {
        $this->boot('pgsql');

        volume_product::upsert([['sku' => 'CAD-01', 'name' => 'Cadeira', 'price' => '1', 'stock' => 1]], 'sku', ['name']);

        $row = $this->pdo->query("SELECT created_at, updated_at FROM products")->fetch(\PDO::FETCH_ASSOC);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}$/', $row['created_at']);
        $this->assertSame($row['created_at'], $row['updated_at']);

        $this->pdo->exec("UPDATE products SET created_at = '2020-01-01T00:00:00', updated_at = '2020-01-01T00:00:00'");
        volume_product::upsert([['sku' => 'CAD-01', 'name' => 'Cadeira 2', 'price' => '1', 'stock' => 1]], 'sku', ['name']);

        $row = $this->pdo->query("SELECT name, created_at, updated_at FROM products")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('Cadeira 2', $row['name']);
        $this->assertSame('2020-01-01T00:00:00', $row['created_at'], 'created_at não muda numa atualização');
        $this->assertNotSame('2020-01-01T00:00:00', $row['updated_at']);
        $this->assertStringContainsString('"updated_at" = EXCLUDED."updated_at"', end($this->pdo->statements));
        $this->assertStringNotContainsString('"created_at" = EXCLUDED', end($this->pdo->statements));

        // Lista padrão (null) também deixa created_at de fora.
        volume_product::upsert([['sku' => 'CAD-01', 'name' => 'Cadeira 3', 'price' => '1', 'stock' => 1]], 'sku');
        $this->assertStringNotContainsString('"created_at" = EXCLUDED', end($this->pdo->statements));
        $this->assertSame('2020-01-01T00:00:00', $this->scalar('SELECT created_at FROM products'));
    }

    public function test_upsert_validates_keys(): void
    {
        $this->boot('pgsql');

        $this->assertSame(0, $this->table('products')->upsert([], 'sku'));

        foreach ([
            fn () => $this->table('products')->upsert([['sku' => 'A', 'name' => 'x']], []),
            fn () => $this->table('products')->upsert([['sku' => 'A', 'name' => 'x']], 'code'),
            fn () => $this->table('products')->upsert([['sku' => 'A', 'name' => 'x']], 'sku', ['price']),
            fn () => $this->table('products')->upsert([['sku' => 'A', 'name' => 'x'], ['sku' => 'B']], 'sku'),
        ] as $bad) {
            try {
                $bad();
                $this->fail('deveria recusar');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // ─── chunk_by_id e lazy_by_id ───────────────────────────────────────────

    public function test_chunk_by_id_walks_pk_without_offset(): void
    {
        $this->boot();
        $this->table('ledger')->insert($this->rows(2500));
        $this->pdo->reset_statements();

        $sizes = [];
        $pages = [];
        $sum   = 0;

        $done = $this->table('ledger')->chunk_by_id(1000, function ($rows, $page) use (&$sizes, &$pages, &$sum) {
            $sizes[] = count($rows->get_items());
            $pages[] = $page;

            foreach ($rows as $row) {
                $sum += $row->amount;
            }
        });

        $this->assertTrue($done);
        $this->assertSame([1000, 1000, 500], $sizes);
        $this->assertSame([1, 2, 3], $pages);
        $this->assertSame(2500 * 2501 / 2, $sum);
        $this->assertSame('SELECT * FROM `ledger` ORDER BY `id` ASC LIMIT 1000', $this->pdo->statements[0]);
        $this->assertSame('SELECT * FROM `ledger` WHERE `id` > ? ORDER BY `id` ASC LIMIT 1000', $this->pdo->statements[1]);

        foreach ($this->pdo->statements as $sql) {
            $this->assertStringNotContainsString('OFFSET', $sql);
        }
    }

    public function test_chunk_by_id_exact_multiple_and_empty(): void
    {
        $this->boot();
        $this->table('ledger')->insert($this->rows(2000));
        $this->pdo->reset_statements();

        $calls = 0;
        $this->table('ledger')->chunk_by_id(1000, function () use (&$calls) { $calls++; });

        $this->assertSame(2, $calls);
        $this->assertCount(3, $this->pdo->statements, 'a terceira consulta vem vazia e encerra');

        $calls = 0;
        $this->assertTrue($this->table('ledger')->where('amount', '<', 0)->chunk_by_id(10, function () use (&$calls) { $calls++; }));
        $this->assertSame(0, $calls);
    }

    public function test_chunk_by_id_keeps_or_conditions_grouped(): void
    {
        $this->boot();
        $this->table('ledger')->insert($this->rows(100));
        $this->pdo->reset_statements();

        $ids = [];

        $this->table('ledger')->where('account', 'C1')->or_where('account', 'C2')->chunk_by_id(5, function ($rows) use (&$ids) {
            foreach ($rows as $row) {
                $ids[] = $row->id;
            }
        });

        $expected = array_values(array_filter(range(1, 100), fn ($i) => in_array($i % 7, [1, 2], true)));
        $this->assertSame($expected, $ids);
        $this->assertSame('SELECT * FROM `ledger` WHERE (`account` = ? OR `account` = ?) AND `id` > ? ORDER BY `id` ASC LIMIT 5', $this->pdo->statements[1]);
    }

    public function test_chunk_by_id_stops_and_survives_deletes(): void
    {
        $this->boot();
        $this->table('ledger')->insert($this->rows(50));

        $pages = 0;
        $this->assertFalse($this->table('ledger')->chunk_by_id(10, function () use (&$pages) {
            $pages++;

            return $pages < 2 ? null : false;
        }));
        $this->assertSame(2, $pages);

        // Apagar o bloco enquanto anda não pula registros (com OFFSET pularia).
        $seen = 0;
        $this->table('ledger')->chunk_by_id(10, function ($rows) use (&$seen) {
            $ids  = array_map(fn ($row) => $row->id, $rows->get_items());
            $seen += count($ids);
            $this->table('ledger')->where_in('id', $ids)->destroy();
        });

        $this->assertSame(50, $seen);
        $this->assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM ledger'));
    }

    public function test_chunk_by_id_with_join_custom_column_and_soft_delete(): void
    {
        $this->boot();
        $this->pdo->exec('CREATE TABLE accounts (code TEXT, label TEXT, deleted_at TEXT NULL)');
        $this->pdo->exec("INSERT INTO accounts VALUES ('C1', 'Caixa', NULL), ('C2', 'Banco', NULL), ('C3', 'Antigo', '2026-01-01')");
        $this->table('ledger')->insert($this->rows(30));
        $this->pdo->reset_statements();

        $labels = [];
        $this->table('ledger')->select('ledger.id', 'accounts.label')->join('accounts', 'accounts.code', '=', 'ledger.account')
            ->chunk_by_id(4, function ($rows) use (&$labels) {
                foreach ($rows as $row) {
                    $labels[$row->id] = $row->label;
                }
            });

        $this->assertCount(14, $labels, 'C1, C2 e C3 têm 5 + 5 + 4 lançamentos');
        $this->assertStringContainsString('`ledger`.`id` > ? ORDER BY `ledger`.`id` ASC', $this->pdo->statements[1]);

        // Coluna própria: anda pelo code, pulando a "lixeira".
        $codes = [];
        $this->table('accounts')->use_soft_deletes()->chunk_by_id(1, function ($rows) use (&$codes) {
            $codes[] = $rows->first()->code;
        }, 'code');
        $this->assertSame(['C1', 'C2'], $codes);

        // Apelido diferente do nome da coluna.
        $aliases = [];
        $this->table('accounts')->select('code as account_code')->chunk_by_id(2, function ($rows) use (&$aliases) {
            foreach ($rows as $row) {
                $aliases[] = $row->account_code;
            }
        }, 'code', 'account_code');
        $this->assertSame(['C1', 'C2', 'C3'], $aliases);
    }

    public function test_chunk_by_id_rejects_bad_usage(): void
    {
        $this->boot();
        $this->table('ledger')->insert($this->rows(3));

        try {
            $this->table('ledger')->chunk_by_id(0, fn () => null);
            $this->fail('bloco zero');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('[id]');
        $this->table('ledger')->select('account')->chunk_by_id(2, fn () => null);
    }

    public function test_lazy_by_id_is_lazy_and_copies_state_now(): void
    {
        $this->boot();
        $this->table('ledger')->insert($this->rows(25));
        $this->pdo->reset_statements();

        $query = $this->table('ledger')->where('amount', '>', 20);
        $items = $query->lazy_by_id(2);

        // Nada roda até o primeiro foreach, e o builder pode ser reusado.
        $this->assertCount(0, $this->pdo->statements);
        $this->assertSame(25, $query->count());

        $ids = [];

        foreach ($items as $row) {
            $ids[] = $row->id;
        }

        $this->assertSame([21, 22, 23, 24, 25], $ids);
    }

    public function test_lazy_by_id_walks_one_million_rows_with_constant_memory(): void
    {
        $this->boot();
        $this->pdo->exec('WITH RECURSIVE n(x) AS (SELECT 1 UNION ALL SELECT x + 1 FROM n WHERE x < 1000000) INSERT INTO ledger (id, account, amount) SELECT x, \'C\', x % 100 FROM n');
        $this->pdo->reset_statements();

        $count   = 0;
        $sum     = 0;
        $before  = memory_get_usage();
        $highest = 0;

        foreach ($this->table('ledger')->lazy_by_id(5000) as $row) {
            $count++;
            $sum += $row->amount;

            if ($count % 50000 === 0) {
                $highest = max($highest, memory_get_usage() - $before);
            }
        }

        $this->assertSame(1000000, $count);
        $this->assertSame(49500000, $sum);
        $this->assertCount(201, $this->pdo->statements, '200 blocos + a consulta vazia do fim');
        // Um bloco de 5000 linhas ocupa poucos MB; carregar tudo passaria de 400 MB.
        $this->assertLessThan(16 * 1024 * 1024, $highest, 'memória cresceu com o número de linhas');
        $this->assertSame(
            'SELECT * FROM `ledger` WHERE `id` > ? ORDER BY `id` ASC LIMIT 5000',
            $this->pdo->statements[200]
        );
    }

    // ─── first_or_new / first_or_create / update_or_create ─────────────────

    public function test_first_or_create_finds_or_creates_through_model(): void
    {
        $this->boot();

        volume_customer::$created = 0;

        $acme = volume_customer::first_or_create(['document' => '111'], ['name' => 'Acme']);
        $this->assertInstanceOf(volume_customer::class, $acme);
        $this->assertTrue($acme->exists);
        $this->assertSame('Acme', $acme->name);
        $this->assertNotNull($acme->created_at, 'passa pelo save(): timestamps');
        $this->assertSame(1, volume_customer::$created, 'passa pelo save(): eventos');

        $again = volume_customer::first_or_create(['document' => '111'], ['name' => 'Outro nome']);
        $this->assertSame('Acme', $again->name);
        $this->assertSame((int) $acme->id, (int) $again->id);
        $this->assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM customers'));
        $this->assertSame(1, volume_customer::$created);

        // null vira IS NULL na busca.
        $none = volume_customer::first_or_create(['document' => '222', 'segment' => null], ['name' => 'Sem segmento']);
        $same = volume_customer::first_or_create(['document' => '222', 'segment' => null]);
        $this->assertSame((int) $none->id, (int) $same->id);
    }

    public function test_first_or_create_recovers_from_race_on_unique_key(): void
    {
        $this->boot();

        // Simula outra requisição gravando o mesmo documento entre o SELECT e o INSERT.
        volume_customer::$beforeCreate = function () {
            volume_customer::$beforeCreate = null;
            $this->pdo->exec("INSERT INTO customers (name, document) VALUES ('Gravado antes', '999')");
        };

        try {
            $customer = volume_customer::first_or_create(['document' => '999'], ['name' => 'Minha tentativa']);
        } finally {
            volume_customer::$beforeCreate = null;
        }

        $this->assertSame('Gravado antes', $customer->name);
        $this->assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM customers WHERE document = '999'"));
    }

    public function test_first_or_create_rethrows_other_errors(): void
    {
        $this->boot();
        $this->pdo->exec('CREATE TABLE strict_customers (id INTEGER PRIMARY KEY, name TEXT NOT NULL, document TEXT)');

        $this->expectException(\PDOException::class);
        $this->table('strict_customers')->first_or_create(['document' => '1'], ['name' => null]);
    }

    public function test_first_or_create_on_plain_table(): void
    {
        $this->boot();

        $row = $this->table('customers')->first_or_create(['document' => '555'], ['name' => 'Sem model']);
        $this->assertInstanceOf(\stdClass::class, $row);
        $this->assertSame('Sem model', $row->name);

        $this->table('customers')->first_or_create(['document' => '555'], ['name' => 'De novo']);
        $this->assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM customers'));
    }

    public function test_first_or_create_respects_scope_of_query(): void
    {
        $this->boot();
        $this->pdo->exec("INSERT INTO customers (name, document, segment) VALUES ('Acme', '111', 'varejo')");

        // A busca usa as condições da query; com OR elas ficam entre parênteses.
        $found = $this->table('customers')->where('segment', 'industria')->or_where('segment', 'varejo')->first_or_create(['document' => '111']);
        $this->assertSame('Acme', $found->name);

        $created = $this->table('customers')->where('segment', 'industria')->first_or_create(['document' => '333'], ['name' => 'Nova']);
        $this->assertSame('Nova', $created->name);
    }

    public function test_first_or_new_does_not_save(): void
    {
        $this->boot();

        $new = volume_customer::first_or_new(['document' => '777'], ['name' => 'Rascunho']);
        $this->assertFalse($new->exists);
        $this->assertSame('Rascunho', $new->name);
        $this->assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM customers'));

        $new->save();
        $this->assertSame((int) $new->id, (int) volume_customer::first_or_new(['document' => '777'])->id);

        $plain = $this->table('customers')->first_or_new(['document' => '888'], ['name' => 'X']);
        $this->assertEquals((object) ['document' => '888', 'name' => 'X'], $plain);
    }

    public function test_update_or_create(): void
    {
        $this->boot();

        $created = volume_customer::update_or_create(['document' => '111'], ['name' => 'Acme']);
        $this->assertSame('Acme', $created->name);

        $updated = volume_customer::update_or_create(['document' => '111'], ['name' => 'Acme Ltda', 'segment' => 'industria']);
        $this->assertSame((int) $created->id, (int) $updated->id);
        $this->assertSame([['Acme Ltda', 'industria']], $this->pdo->query('SELECT name, segment FROM customers')->fetchAll(\PDO::FETCH_NUM));

        // Sem model: atualiza pela PK da linha encontrada.
        $this->pdo->exec("INSERT INTO customers (name, document) VALUES ('Beta', '222')");
        $row = $this->table('customers')->update_or_create(['document' => '222'], ['name' => 'Beta SA']);
        $this->assertSame('Beta SA', $row->name);
        $this->assertSame(2, (int) $this->scalar('SELECT COUNT(*) FROM customers'));

        $row = $this->table('customers')->update_or_create(['document' => '333'], ['name' => 'Cora']);
        $this->assertSame('Cora', $row->name);
        $this->assertSame(3, (int) $this->scalar('SELECT COUNT(*) FROM customers'));

        // Sem valores: só garante que existe.
        $this->assertSame('Cora', $this->table('customers')->update_or_create(['document' => '333'])->name);
    }

    public function test_find_or_create_requires_attributes(): void
    {
        $this->boot();

        foreach (['first_or_create', 'update_or_create', 'first_or_new'] as $method) {
            try {
                volume_customer::$method([], ['name' => 'x']);
                $this->fail("{$method} sem atributos");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_fillable_is_respected_in_strict_mode(): void
    {
        $this->boot();
        model::strict_mode(true);

        $this->expectExceptionMessage('não permitido');
        volume_customer::first_or_create(['document' => '1'], ['name' => 'Acme', 'is_admin' => 1]);
    }
}

enum volume_status: string
{
    case paid = 'paid';
}

class volume_label implements \Stringable
{
    public function __construct(private string $value)
    {
    }

    public function __toString(): string
    {
        return $this->value;
    }
}

class volume_customer extends model
{
    public static int $created = 0;

    /** @var \Closure|null Roda antes do INSERT (simula concorrência). */
    public static ?\Closure $beforeCreate = null;

    protected string $table = 'customers';
    protected $fillable = ['name', 'document', 'segment'];

    protected static function booted(): void
    {
        static::creating(function () {
            if (static::$beforeCreate !== null) {
                (static::$beforeCreate)();
            }
        });

        static::created(function () {
            static::$created++;
        });
    }
}

class volume_product extends model
{
    protected string $table = 'products';
    protected $fillable = ['sku', 'name', 'price', 'stock'];
}
