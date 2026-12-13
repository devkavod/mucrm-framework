<?php

namespace MUCRM\Tests\query_builder;

use InvalidArgumentException;
use MUCRM\engine\eloquent\builder;
use MUCRM\engine\eloquent\query\expression;
use MUCRM\Tests\support\fake_pdo;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Agregados no SQL (sum, avg, min, max, pluck, value), distinct, having e when().
 *
 * Executa no SQLite com as gramáticas MySQL e SQL Server (fake_pdo) e confere o
 * SQL gerado de cada banco. O que usa TOP N (value, paginação) roda só com a
 * gramática MySQL: o SQLite não entende TOP. Os três bancos reais estão em
 * tests/database/enterprise_live_test.php.
 */
class aggregates_test extends query_builder_case
{
    private function seed(string $driver): PDO
    {
        $pdo = $this->connection($driver);

        $pdo->exec('CREATE TABLE IF NOT EXISTS invoices (id INTEGER PRIMARY KEY, customer_id INTEGER, status TEXT, amount INTEGER, quantity INTEGER, unit_price INTEGER, issued_at TEXT, deleted_at TEXT NULL)');
        $pdo->exec('CREATE TABLE IF NOT EXISTS customers (id INTEGER PRIMARY KEY, name TEXT, segment TEXT)');
        $pdo->exec('DELETE FROM invoices');
        $pdo->exec('DELETE FROM customers');

        $pdo->exec("INSERT INTO customers VALUES (1, 'Acme', 'industria'), (2, 'Beta', 'varejo'), (3, 'Cora', 'varejo')");
        $pdo->exec("INSERT INTO invoices VALUES
            (1, 1, 'paid', 1000, 2, 500, '2026-03-01', NULL),
            (2, 1, 'paid', 3000, 3, 1000, '2026-03-10', NULL),
            (3, 2, 'open', 500, 1, 500, '2026-03-15', NULL),
            (4, 2, 'paid', 1500, 5, 300, '2026-04-01', NULL),
            (5, 3, 'paid', 200, 2, 100, '2026-04-02', NULL),
            (6, 3, 'paid', 9999, 1, 9999, '2026-04-03', '2026-04-05')");

        return $pdo;
    }

    private function invoices(string $driver): builder
    {
        return $this->query($driver, 'invoices');
    }

    private function last_sql(string $driver): string
    {
        /** @var fake_pdo $pdo */
        $pdo = $this->connection($driver);

        return (string) end($pdo->statements);
    }

    // ─── Agregados ──────────────────────────────────────────────────────────

    #[DataProvider('drivers')]
    public function test_sum_avg_min_max_run_in_sql(string $driver): void
    {
        $this->seed($driver);

        $this->assertSame(16199, $this->invoices($driver)->sum('amount'));
        $this->assertSame(5700, $this->invoices($driver)->where('status', 'paid')->where('issued_at', '<', '2026-04-03')->sum('amount'));
        $this->assertSame(200, $this->invoices($driver)->min('amount'));
        $this->assertSame(9999, $this->invoices($driver)->max('amount'));
        $this->assertSame('2026-04-03', $this->invoices($driver)->max('issued_at'));
        $this->assertEqualsWithDelta(1000.0, $this->invoices($driver)->where('customer_id', 2)->avg('amount'), 0.0001);
        $this->assertEqualsWithDelta(1000.0, $this->invoices($driver)->where('customer_id', 2)->average('amount'), 0.0001);

        // Um SELECT só, com o agregado no banco.
        $this->invoices($driver)->where('status', 'paid')->sum('amount');
        $this->assertSame(
            'SELECT SUM(' . $this->q($driver, 'amount') . ') AS ' . $this->q($driver, 'aggregate') . ' FROM ' . $this->q($driver, 'invoices') . ' WHERE ' . $this->q($driver, 'status') . ' = ?',
            $this->last_sql($driver)
        );
    }

    #[DataProvider('drivers')]
    public function test_empty_results(string $driver): void
    {
        $this->seed($driver);

        $this->assertSame(0, $this->invoices($driver)->where('status', 'cancelled')->sum('amount'));
        $this->assertNull($this->invoices($driver)->where('status', 'cancelled')->avg('amount'));
        $this->assertNull($this->invoices($driver)->where('status', 'cancelled')->min('amount'));
        $this->assertNull($this->invoices($driver)->where('status', 'cancelled')->max('amount'));
        $this->assertSame([], $this->invoices($driver)->where('status', 'cancelled')->pluck('id'));
    }

    #[DataProvider('drivers')]
    public function test_aggregates_respect_soft_delete(string $driver): void
    {
        $this->seed($driver);

        $this->assertSame(6200, $this->invoices($driver)->use_soft_deletes()->sum('amount'));
        $this->assertSame(16199, $this->invoices($driver)->use_soft_deletes()->with_deleted()->sum('amount'));
        $this->assertSame(9999, $this->invoices($driver)->use_soft_deletes()->only_deleted()->sum('amount'));
        $this->assertSame(3000, $this->invoices($driver)->use_soft_deletes()->max('amount'));
        $this->assertSame([5], $this->invoices($driver)->use_soft_deletes()->where('customer_id', 3)->pluck('id'));

        // OR das condições não escapa do filtro de soft delete.
        $this->assertSame(
            700,
            $this->invoices($driver)->use_soft_deletes()->where('customer_id', 3)->or_where('status', 'open')->sum('amount')
        );
    }

    #[DataProvider('drivers')]
    public function test_aggregates_with_join_and_expression(string $driver): void
    {
        $this->seed($driver);

        $retail = $this->invoices($driver)
            ->join('customers', 'customers.id', '=', 'invoices.customer_id')
            ->where('customers.segment', 'varejo')
            ->sum('invoices.amount');

        $this->assertSame(12199, $retail);

        $this->assertSame(
            16199,
            $this->invoices($driver)->sum(new expression('quantity * unit_price'))
        );

        $this->assertSame(
            ['Acme', 'Acme', 'Beta'],
            $this->invoices($driver)
                ->join('customers', 'customers.id', '=', 'invoices.customer_id')
                ->where('invoices.issued_at', '<', '2026-04-01')
                ->order_by('invoices.id')
                ->pluck('customers.name')
        );
    }

    #[DataProvider('drivers')]
    public function test_aggregate_ignores_order_and_select_raw_bindings(string $driver): void
    {
        $this->seed($driver);

        $total = $this->invoices($driver)
            ->select_raw('amount + ? AS bumped', [1])
            ->where('customer_id', 1)
            ->order_by('id', 'DESC')
            ->sum('amount');

        $this->assertSame(4000, $total);
        $this->assertStringNotContainsString('ORDER BY', $this->last_sql($driver));
    }

    public function test_sum_keeps_decimal_text_and_normalizes_sqlserver_leading_dot(): void
    {
        $pdo = $this->connection('mysql');
        $pdo->exec('CREATE TABLE prices (id INTEGER PRIMARY KEY, value TEXT)');
        $pdo->exec("INSERT INTO prices VALUES (1, '0.10'), (2, '0.20')");

        // SQLite soma texto como REAL: 0.1 + 0.2 = 0.30000000000000004 (float). O
        // banco real com DECIMAL devolve '0.30' (enterprise_live_test).
        $this->assertIsFloat($this->query('mysql', 'prices')->sum('value'));

        $q = $this->query('mysql', 'prices');
        $normalize = (new \ReflectionMethod($q, 'normalize_number'));

        $this->assertSame('0.30', $normalize->invoke($q, '.30'));
        $this->assertSame('-0.30', $normalize->invoke($q, '-.30'));
        $this->assertSame('1530.75', $normalize->invoke($q, '1530.75'));
        $this->assertSame(42, $normalize->invoke($q, '42'));
        $this->assertSame(-7, $normalize->invoke($q, '-7'));
        $this->assertSame('99999999999999999999', $normalize->invoke($q, '99999999999999999999'));
        $this->assertSame(1.5, $normalize->invoke($q, 1.5));
    }

    public function test_aggregate_rejects_bad_input(): void
    {
        $this->seed('mysql');

        try {
            $this->invoices('mysql')->aggregate('MEDIAN', 'amount');
            $this->fail('agregado desconhecido deveria falhar');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('MEDIAN', $e->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $this->invoices('mysql')->sum('amount as total');
    }

    public function test_sql_server_avg_keeps_decimals(): void
    {
        $this->seed('sqlsrv');

        $this->invoices('sqlsrv')->avg('amount');
        $this->assertSame('SELECT AVG([amount] * 1.0) AS [aggregate] FROM [invoices]', $this->last_sql('sqlsrv'));

        // (1000 + 3000 + 500 + 1500 + 200 + 9999) / 6
        $this->assertEqualsWithDelta(2699.8333, $this->invoices('sqlsrv')->avg('amount'), 0.001);
    }

    public function test_postgres_sql(): void
    {
        $q = new builder(new fake_pdo('pgsql'), 'invoices');

        $this->assertSame(
            'SELECT DISTINCT "customer_id" FROM "invoices" GROUP BY "customer_id" HAVING SUM("amount") > ? ORDER BY "customer_id" ASC LIMIT 5',
            $q->distinct()->select('customer_id')->group_by('customer_id')->having('SUM(amount)', '>', 100)->order_by('customer_id')->limit(5)->to_sql()
        );
    }

    // ─── pluck e value ──────────────────────────────────────────────────────

    #[DataProvider('drivers')]
    public function test_pluck_with_and_without_key(string $driver): void
    {
        $this->seed($driver);

        $customers = $this->query($driver, 'customers');

        $this->assertSame(['Cora', 'Beta', 'Acme'], $customers->order_by('name', 'DESC')->pluck('name'));
        $this->assertSame([1 => 'Acme', 2 => 'Beta', 3 => 'Cora'], $this->query($driver, 'customers')->order_by('id')->pluck('name', 'id'));
        $this->assertSame(['industria' => 'Acme', 'varejo' => 'Cora'], $this->query($driver, 'customers')->order_by('id')->pluck('name', 'segment'));

        // Não monta models nem collection: é um array cru.
        $this->assertSame([2, 3], $this->query($driver, 'customers')->where('segment', 'varejo')->order_by('id')->pluck('id'));
    }

    public function test_value_reads_first_row(): void
    {
        $this->seed('mysql');

        $this->assertSame('open', $this->invoices('mysql')->where('id', 3)->value('status'));
        $this->assertSame(9999, $this->invoices('mysql')->order_by('amount', 'DESC')->value('amount'));
        $this->assertNull($this->invoices('mysql')->where('id', 999)->value('status'));
        $this->assertStringEndsWith('LIMIT 1', $this->last_sql('mysql'));
    }

    public function test_value_on_sql_server_uses_top(): void
    {
        $pdo = new class ('sqlsrv') extends fake_pdo {
            public function prepare(string $query, array $options = []): \PDOStatement|false
            {
                $this->statements[] = $query;

                // O SQLite não entende TOP: tira só para executar.
                return parent::prepare(preg_replace('/^SELECT TOP (\d+) (.*)$/s', 'SELECT $2 LIMIT $1', $query), $options);
            }
        };

        $pdo->exec("CREATE TABLE orders (id INTEGER PRIMARY KEY, number TEXT, status TEXT)");
        $pdo->exec("INSERT INTO orders VALUES (1, 'PED-1001', 'shipped'), (2, 'PED-1002', 'new')");

        $this->assertSame('new', (new builder($pdo, 'orders'))->where('number', 'PED-1002')->value('status'));
        $this->assertContains('SELECT TOP 1 [status] FROM [orders] WHERE [number] = ?', $pdo->statements);
    }

    // ─── distinct ───────────────────────────────────────────────────────────

    #[DataProvider('drivers')]
    public function test_distinct_get_and_count(string $driver): void
    {
        $this->seed($driver);

        $ids = $this->invoices($driver)->select('customer_id')->distinct()->order_by('customer_id')->get()->pluck('customer_id');
        $this->assertSame([1, 2, 3], array_values($ids));

        $this->assertSame(3, $this->invoices($driver)->select('customer_id')->distinct()->count());
        $this->assertSame(3, $this->invoices($driver)->select('customer_id')->distinct()->where('status', 'paid')->where('amount', '>', 1000)->count());
        $this->assertSame(6, $this->invoices($driver)->select('customer_id')->distinct(false)->count());
        $this->assertSame(['varejo', 'industria'], $this->query($driver, 'customers')->distinct()->order_by('segment', 'DESC')->pluck('segment'));

        // Média dos clientes distintos (subquery).
        $this->assertEqualsWithDelta(2.0, $this->invoices($driver)->select('customer_id')->distinct()->avg('customer_id'), 0.0001);
    }

    public function test_distinct_sql(): void
    {
        $this->assertSame('SELECT DISTINCT `customer_id` FROM `invoices`', $this->invoices('mysql')->select('customer_id')->distinct()->to_sql());
        $this->assertSame('SELECT DISTINCT TOP 5 [customer_id] FROM [invoices]', $this->invoices('sqlsrv')->select('customer_id')->distinct()->limit(5)->to_sql());
    }

    public function test_distinct_pagination_on_sql_server_groups_by_columns(): void
    {
        $sql = $this->invoices('sqlsrv')->select('customer_id', 'status as situation')->distinct()->order_by('customer_id')->limit(10)->offset(10)->to_sql();

        $this->assertSame(
            'SELECT [customer_id], [status] AS [situation] FROM (SELECT [customer_id], [status] AS [situation], ROW_NUMBER() OVER (ORDER BY [customer_id] ASC) AS [__row_num__] FROM [invoices] GROUP BY [customer_id], [status]) AS [__paged__] WHERE [__row_num__] BETWEEN 11 AND 20 ORDER BY [__row_num__] ASC',
            $sql
        );

        try {
            $this->invoices('sqlsrv')->distinct()->limit(10)->offset(0)->to_sql();
            $this->fail('distinct com * não pode ser paginado no SQL Server');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('colunas simples', $e->getMessage());
        }

        $this->expectException(\LogicException::class);
        $this->invoices('sqlsrv')->select('customer_id')->distinct()->group_by('customer_id')->limit(10)->offset(0)->to_sql();
    }

    public function test_distinct_paginate_runs_without_pk_tiebreak(): void
    {
        $this->seed('mysql');

        $page = $this->invoices('mysql')->select('customer_id')->distinct()->order_by('customer_id')->paginate(2, 2);

        $this->assertSame(3, $page->total);
        $this->assertSame([3], array_values($page->items->pluck('customer_id')));
        $this->assertStringNotContainsString('`id`', $this->last_sql('mysql'));
    }

    // ─── having ─────────────────────────────────────────────────────────────

    #[DataProvider('drivers')]
    public function test_group_by_with_having(string $driver): void
    {
        $this->seed($driver);

        $rows = $this->invoices($driver)
            ->select_raw('customer_id, SUM(amount) AS spent')
            ->group_by('customer_id')
            ->having('SUM(amount)', '>', 1000)
            ->order_by('customer_id')
            ->get();

        $this->assertSame([1, 2, 3], array_values($rows->pluck('customer_id')));

        $big = $this->invoices($driver)
            ->select_raw('customer_id, SUM(amount) AS spent')
            ->where('status', 'paid')
            ->group_by('customer_id')
            ->having_raw('SUM(amount) BETWEEN ? AND ?', [1000, 5000])
            ->order_by('customer_id')
            ->get();

        $this->assertSame([1, 2], array_values($big->pluck('customer_id')));
        $this->assertSame([4000, 1500], array_values($big->pluck('spent')));
    }

    #[DataProvider('drivers')]
    public function test_binding_order_select_join_where_having(string $driver): void
    {
        $this->seed($driver);

        $rows = $this->invoices($driver)
            ->select_raw('invoices.customer_id, SUM(invoices.amount) + ? AS spent', [1])
            ->join_raw('customers', 'customers.id = invoices.customer_id AND customers.segment <> ?', ['industria'])
            ->where('invoices.status', 'paid')
            ->group_by('invoices.customer_id')
            ->having('COUNT(invoices.id)', '>=', 1)
            ->or_having_raw('SUM(invoices.amount) > ?', [100000])
            ->order_by('invoices.customer_id')
            ->get();

        // Beta: só a fatura paga (1500); Cora: 200 + 9999 (sem soft delete aqui).
        $this->assertSame([2, 3], array_values($rows->pluck('customer_id')));
        $this->assertSame([1501, 10200], array_values($rows->pluck('spent')));
    }

    #[DataProvider('drivers')]
    public function test_having_shortcuts_and_validation(string $driver): void
    {
        $this->seed($driver);

        $exact = $this->invoices($driver)->select('customer_id')->group_by('customer_id')->having(new expression('COUNT(*)'), 2)->count();
        $this->assertSame(3, $exact);

        $none = $this->invoices($driver)->select('customer_id')->group_by('customer_id')->having('COUNT(id)', '>', 5)->or_having('COUNT(id)', 9)->count();
        $this->assertSame(0, $none);

        foreach ([fn () => $this->invoices($driver)->having('amount', 'DROP', 1), fn () => $this->invoices($driver)->having('amount', 'IN', [1]), fn () => $this->invoices($driver)->having_raw('  ')] as $bad) {
            try {
                $bad();
                $this->fail('deveria recusar');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[DataProvider('drivers')]
    public function test_count_exists_and_aggregates_over_grouped_query(string $driver): void
    {
        $this->seed($driver);

        $grouped = fn () => $this->invoices($driver)
            ->select_raw('customer_id, SUM(amount) AS spent')
            ->group_by('customer_id');

        // count() conta grupos, não linhas.
        $this->assertSame(3, $grouped()->count());
        $this->assertSame(1, $grouped()->having('SUM(amount)', '>', 5000)->count());
        $this->assertTrue($grouped()->having('SUM(amount)', '>', 5000)->exists());
        $this->assertFalse($grouped()->having('SUM(amount)', '>', 50000)->exists());

        // Agregado sobre o resultado agrupado: média e máximo gasto por cliente.
        $this->assertEqualsWithDelta(16199 / 3, $grouped()->avg('spent'), 0.001);
        $this->assertSame(10199, $grouped()->max('spent'));
        $this->assertSame(16199, $grouped()->sum('spent'));
        $this->assertSame(3, $grouped()->aggregate('COUNT', '*'));
    }

    public function test_paginate_grouped_query_counts_groups(): void
    {
        $this->seed('mysql');

        $page = $this->invoices('mysql')
            ->select_raw('customer_id, SUM(amount) AS spent')
            ->group_by('customer_id')
            ->order_by('customer_id')
            ->paginate(2, 1);

        $this->assertSame(3, $page->total);
        $this->assertSame(2, $page->lastPage);
        $this->assertCount(2, $page->items->get_items());
    }

    public function test_having_sql_position(): void
    {
        $this->assertSame(
            'SELECT TOP 3 [customer_id] FROM [invoices] WHERE [status] = ? GROUP BY [customer_id] HAVING SUM([amount]) > ? OR COUNT(*) > ? ORDER BY [customer_id] ASC',
            $this->invoices('sqlsrv')->select('customer_id')->where('status', 'paid')->group_by('customer_id')
                ->having('SUM(amount)', '>', 1)->or_having_raw('COUNT(*) > ?', [2])->order_by('customer_id')->limit(3)->to_sql()
        );

        $q = $this->invoices('mysql')->select('customer_id')->where('status', 'paid')->group_by('customer_id')->having_raw('SUM(amount) > ?', [9]);
        $this->assertSame(['paid', 9], $q->get_final_bindings());
    }

    public function test_having_inside_sql_server_pagination(): void
    {
        $sql = $this->invoices('sqlsrv')->select('customer_id')->group_by('customer_id')->having('SUM(amount)', '>', 1)
            ->order_by('customer_id')->limit(5)->offset(5)->to_sql();

        $this->assertStringContainsString('GROUP BY [customer_id] HAVING SUM([amount]) > ?) AS [__paged__]', $sql);
    }

    #[DataProvider('drivers')]
    public function test_builder_is_reset_after_terminal_calls(string $driver): void
    {
        $this->seed($driver);

        $q = $this->invoices($driver)->select('customer_id')->distinct()->group_by('customer_id')->having('COUNT(*)', '>', 1)->where('status', 'paid');
        $q->count();

        $this->assertFalse($q->is_distinct());
        $this->assertSame([], $q->get_havings());
        $this->assertSame([], $q->get_final_bindings());
    }

    // ─── when / unless ──────────────────────────────────────────────────────

    #[DataProvider('drivers')]
    public function test_when_and_unless(string $driver): void
    {
        $this->seed($driver);

        $filter = fn (?string $status, ?int $customer = null) => $this->invoices($driver)
            ->when($status, fn (builder $q, $value) => $q->where('status', $value))
            ->when($customer, fn (builder $q, $value) => $q->where('customer_id', $value), fn (builder $q) => $q->where('customer_id', '<>', 3))
            ->count();

        $this->assertSame(4, $filter(null));
        $this->assertSame(1, $filter('open'));
        $this->assertSame(2, $filter('paid', 3));

        $this->assertSame(6, $this->invoices($driver)->unless(true, fn (builder $q) => $q->where('id', 0))->count());
        $this->assertSame(0, $this->invoices($driver)->unless(false, fn (builder $q) => $q->where('id', 0))->count());
        $this->assertSame(1, $this->invoices($driver)->unless(true, fn () => null, fn (builder $q) => $q->where('id', 1))->count());

        // Condição em Closure, e callback que devolve outro valor (não a query).
        $this->assertSame(4, $this->invoices($driver)->when(fn (builder $q) => $q->get_table() === 'invoices', fn (builder $q) => $q->where('customer_id', '<', 3)->count()));
        $this->assertSame('sem filtro', $this->invoices($driver)->when(0, fn () => 'filtrou', fn () => 'sem filtro'));
        $this->assertInstanceOf(builder::class, $this->invoices($driver)->when('', fn () => 'nunca'));
        $this->assertInstanceOf(builder::class, $this->invoices($driver)->when(true, function () {
        }));
    }
}
