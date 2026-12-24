<?php

namespace MUCRM\Tests\database;

use MUCRM\engine\console\jobs_failed_command;
use MUCRM\engine\console\output;
use MUCRM\engine\core\config;
use MUCRM\engine\database\connection;
use MUCRM\engine\eloquent\builder;
use MUCRM\engine\eloquent\concerns\soft_deletes;
use MUCRM\engine\eloquent\container;
use MUCRM\engine\eloquent\model;
use MUCRM\engine\queue\database_queue;
use MUCRM\engine\queue\failed_jobs;
use MUCRM\engine\queue\queue;
use MUCRM\engine\queue\worker;
use MUCRM\shared\jobs\worker_fixture\recorded_job;
use MUCRM\shared\jobs\worker_fixture\worker_probe;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../queue/fixtures/worker_jobs.php';

/**
 * Itens do empresa-grande.md contra bancos REAIS (opcional).
 *
 * Roda só com as variáveis de ambiente de cada banco:
 *
 *   MUCRM_TEST_SQLSRV_DSN="sqlsrv:Server=localhost;Database=tempdb;TrustServerCertificate=1"
 *   MUCRM_TEST_MYSQL_DSN="mysql:host=127.0.0.1;dbname=mucrm_fw_test;charset=utf8mb4"
 *   MUCRM_TEST_PGSQL_DSN="pgsql:host=127.0.0.1;dbname=mucrm_fw_test"
 *   (e _USER / _PASS de cada um, quando precisar)
 *
 * MySQL e PostgreSQL usam TEMPORARY TABLE (some quando a conexão fecha). No SQL
 * Server a tabela tem nome único e é apagada no fim do teste; use o tempdb.
 */
class enterprise_live_test extends TestCase
{
    private ?PDO $pdo = null;
    private string $driver = '';

    /** @var list<string> Tabelas criadas no SQL Server, apagadas no tearDown. */
    private array $created = [];

    public static function live_drivers(): array
    {
        return ['sqlsrv' => ['sqlsrv'], 'mysql' => ['mysql'], 'pgsql' => ['pgsql']];
    }

    protected function tearDown(): void
    {
        foreach ($this->created as $table) {
            $this->pdo?->exec("IF OBJECT_ID('{$table}') IS NOT NULL DROP TABLE {$table}");
        }

        $this->created = [];
        $this->pdo     = null;
        model::strict_mode(false);
        connection::flush();
    }

    // ─── 2. Decimal sem perder centavo ──────────────────────────────────────

    #[DataProvider('live_drivers')]
    public function test_decimal_column_round_trip(string $driver): void
    {
        $this->connect($driver);
        $this->create_table('live_invoices', [
            'id'    => $this->auto_id(),
            'total' => 'DECIMAL(15,2) NULL',
            'meta'  => $this->text_type() . ' NULL',
            'paid'  => $this->bool_type() . ' NULL',
        ]);

        live_invoice::$liveTable = $this->table('live_invoices');

        $invoice = new live_invoice(['total' => 0.1 + 0.2, 'meta' => ['cliente' => 'Acme'], 'paid' => false]);
        $invoice->save();

        // Consulta crua, com as opções do framework: '0.30' também no sqlsrv (sem
        // SQLSRV_ATTR_FORMAT_DECIMALS ele devolve '.30').
        $row = $this->pdo->query('SELECT total, meta, paid FROM ' . $this->table('live_invoices'))->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('0.30', (string) $row['total']);
        $this->assertSame('{"cliente":"Acme"}', (string) $row['meta']);
        $this->assertSame('0', (string) (int) $row['paid']);

        $loaded = live_invoice::query()->first();
        $this->assertSame('0.30', $loaded->total);
        $this->assertSame(['cliente' => 'Acme'], $loaded->meta);
        $this->assertFalse($loaded->paid);

        // Somar no banco: o valor que voltou é o exato.
        $loaded->total = '1234567890123.45';
        $loaded->save();
        $this->assertSame('1234567890123.45', live_invoice::query()->first()->total);
    }

    // ─── 3. Transação aninhada ──────────────────────────────────────────────

    #[DataProvider('live_drivers')]
    public function test_nested_transaction_uses_real_savepoints(string $driver): void
    {
        $this->connect($driver);
        $this->create_table('live_orders', ['id' => $this->auto_id(), 'code' => 'VARCHAR(30) NOT NULL']);

        $table  = $this->table('live_orders');
        $db     = connection::swap_for_test($this->pdo);
        $insert = fn (string $code) => $db->prepare("INSERT INTO {$table} (code) VALUES (?)")->execute([$code]);
        $ran    = [];

        $db->transaction(function () use ($db, $insert, &$ran) {
            $insert('pedido');
            connection::after_commit(function () use (&$ran) { $ran[] = 'pedido'; });

            try {
                $db->transaction(function () use ($insert, &$ran) {
                    $insert('estoque');
                    connection::after_commit(function () use (&$ran) { $ran[] = 'estoque'; });
                    throw new \RuntimeException('sem estoque');
                });
            } catch (\RuntimeException) {
            }

            $db->transaction(fn () => $insert('financeiro'));
        });

        $codes = $this->pdo->query("SELECT code FROM {$table} ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame(['pedido', 'financeiro'], $codes);
        $this->assertSame(['pedido'], $ran);
        $this->assertFalse($this->pdo->inTransaction());

        // Erro sem captura desfaz tudo, no banco de verdade.
        try {
            $db->transaction(function () use ($db, $insert) {
                $insert('outro');
                $db->transaction(function () use ($insert) {
                    $insert('dentro');
                    throw new \RuntimeException('falhou');
                });
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame(2, (int) $this->pdo->query("SELECT COUNT(*) FROM {$table}")->fetchColumn());
    }

    // ─── 4. Conexões nomeadas ───────────────────────────────────────────────

    public function test_mysql_and_sql_server_in_the_same_process(): void
    {
        if (!getenv('MUCRM_TEST_MYSQL_DSN') || !getenv('MUCRM_TEST_SQLSRV_DSN')) {
            $this->markTestSkipped('Defina MUCRM_TEST_MYSQL_DSN e MUCRM_TEST_SQLSRV_DSN para testar duas conexões reais.');
        }

        // ERP no SQL Server.
        $this->connect('sqlsrv');
        $this->create_table('live_erp', ['id' => $this->auto_id(), 'name' => 'NVARCHAR(50) NOT NULL']);
        live_erp_customer::$liveTable = $this->table('live_erp');
        $erpPdo = $this->pdo;
        $erp    = connection::swap_for_test($erpPdo, [], 'erp');

        // Site no MySQL (a conexão padrão).
        $this->connect('mysql');
        $this->create_table('live_site', ['id' => $this->auto_id(), 'name' => 'VARCHAR(50) NOT NULL']);
        $site = connection::swap_for_test($this->pdo);
        container::set('db', $site);

        try {
            (new live_site_customer(['name' => 'Maria']))->save();
            (new live_erp_customer(['name' => 'Acme Ltda']))->save();

            $this->assertSame(['Maria'], live_site_customer::query()->get()->pluck('name'));
            $this->assertSame(['Acme Ltda'], live_erp_customer::query()->get()->pluck('name'));
            $this->assertSame('mysql', $site->driver_name());
            $this->assertSame('sqlsrv', $erp->driver_name());

            // Rollback no ERP não mexe no site, e vice-versa.
            try {
                $erp->transaction(function () use ($site) {
                    (new live_erp_customer(['name' => 'Some']))->save();
                    $site->transaction(fn () => (new live_site_customer(['name' => 'Fica']))->save());
                    throw new \RuntimeException('erro no ERP');
                });
            } catch (\RuntimeException) {
            }

            $this->assertSame(['Maria', 'Fica'], live_site_customer::query()->order_by('id')->get()->pluck('name'));
            $this->assertSame(['Acme Ltda'], live_erp_customer::query()->get()->pluck('name'));
        } finally {
            $erpPdo->exec('DROP TABLE ' . live_erp_customer::$liveTable);
            $this->created = array_values(array_diff($this->created, [live_erp_customer::$liveTable]));
        }
    }

    // ─── 5. Fila: prioridade e job falho de volta com um comando ────────────

    #[DataProvider('live_drivers')]
    public function test_queue_priority_and_retry_of_failed_job(string $driver): void
    {
        $this->connect($driver);
        $this->create_queue_tables();

        if (!config('system.app_key')) {
            config::set('system.app_key', 'test-key-live-queue');
        }

        connection::swap_for_test($this->pdo);
        queue::set_driver(new database_queue());
        worker_probe::reset();

        try {
            $push = function (string $name, string $queue, array $data = []): void {
                $job        = new recorded_job(['name' => $name] + $data);
                $job->queue = $queue;
                $this->assertTrue(queue::push($job));
            };

            // Prioridade: a fila high esvazia antes da default, na consulta real de cada banco.
            $push('default-1', 'default');
            $push('high-1', 'high');
            $push('high-2', 'high');

            (new worker('high,default'))->run();

            $this->assertSame(['high-1', 'high-2', 'default-1'], worker_probe::$ran);
            $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM queue_jobs')->fetchColumn());

            // Job com defeito ($tries = 1): vai para queue_failed_jobs.
            worker_probe::reset();
            worker_probe::$broken = true;
            $push('nota-fiscal', 'default', ['fail_while_broken' => true]);

            (new worker('default'))->run();

            $this->assertSame([], worker_probe::$finished);
            $this->assertSame(1, failed_jobs::count());
            $failed = failed_jobs::all()[0];
            $this->assertSame(recorded_job::class, $failed['job']);
            $this->assertStringContainsString('falha proposital em nota-fiscal', $failed['error']);

            // Corrigido o defeito, um comando devolve o job e o worker o executa.
            worker_probe::$broken = false;
            $out  = output::buffer();
            $code = (new jobs_failed_command())->handle(['mucrm', 'jobs:retry', $failed['id']], $out);
            $this->assertSame(0, $code);

            (new worker('default'))->run();

            $this->assertSame(['nota-fiscal'], worker_probe::$finished);
            $this->assertSame(0, failed_jobs::count());
            $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM queue_jobs')->fetchColumn());

            // flush --older: só apaga o que é mais antigo.
            worker_probe::$broken = true;
            $push('antigo', 'default', ['fail_while_broken' => true]);
            (new worker())->run();
            $this->pdo->exec("UPDATE queue_failed_jobs SET failed_at = '2020-01-01T00:00:00'");
            $push('recente', 'default', ['fail_while_broken' => true]);
            (new worker())->run();

            $this->assertSame(1, failed_jobs::flush('7d'));
            $this->assertSame(1, failed_jobs::count());
            $this->assertSame(1, failed_jobs::flush());
        } finally {
            queue::set_driver(null);
            worker_probe::reset();
        }
    }

    // ─── 8. ORM de relatório e de volume ────────────────────────────────────

    #[DataProvider('live_drivers')]
    public function test_report_aggregates_run_in_the_database(string $driver): void
    {
        $this->connect($driver);
        $this->create_billing_tables();

        $billing   = $this->table('live_billing');
        $customers = $this->table('live_customers');
        $q         = fn () => new builder($this->pdo, $billing);

        // Total do mês num SELECT SUM, com o valor exato do DECIMAL.
        $march = $q()->where('issued_at', '>=', '2026-03-01')->where('issued_at', '<', '2026-04-01')->where_null('deleted_at');
        $this->assertSame('4500.50', $march->sum('total'));
        $this->assertSame('0.30', $q()->where_in('id', [7, 8])->sum('total'));
        $this->assertSame(0, $q()->where('status', 'cancelled')->sum('total'));

        // AVG de coluna inteira com casas decimais também no SQL Server.
        $this->assertEqualsWithDelta(1.5, $q()->where_in('quantity', [1, 2])->where('customer_id', 1)->avg('quantity'), 0.0001);
        $this->assertSame('2026-03-01', substr((string) $q()->min('issued_at'), 0, 10));
        $this->assertSame('2026-04-20', substr((string) $q()->max('issued_at'), 0, 10));
        $this->assertNull($q()->where('status', 'cancelled')->max('total'));

        // Soft delete do model entra no agregado.
        live_billing::$liveTable = $billing;
        $this->assertSame('6700.80', live_billing::query()->sum('total'));
        $this->assertSame('7700.80', live_billing::with_deleted()->sum('total'));
        $this->assertSame(7, live_billing::query()->count());

        // JOIN.
        $retail = $q()->join($customers, "{$customers}.id", '=', "{$billing}.customer_id")
            ->where("{$customers}.segment", 'varejo')->where_null("{$billing}.deleted_at")
            ->sum("{$billing}.total");
        $this->assertSame('1700.30', $retail);

        // GROUP BY + HAVING com binding, contagem de grupos e média por cliente.
        $grouped = fn () => $q()->select_raw('customer_id, SUM(total) AS spent')->where_null('deleted_at')->group_by('customer_id');

        $big = $grouped()->having_raw('SUM(total) > ?', [1000])->order_by('customer_id')->get();
        $this->assertSame([1, 2], array_map('intval', array_values($big->pluck('customer_id'))));
        $this->assertSame(3, $grouped()->count());
        $this->assertSame(1, $grouped()->having('SUM(total)', '>', 4000)->count());
        $this->assertTrue($grouped()->having('SUM(total)', '>', 4000)->exists());
        $this->assertEqualsWithDelta(6700.80 / 3, $grouped()->avg('spent'), 0.001);

        // DISTINCT, inclusive paginado (no SQL Server vira GROUP BY dentro do ROW_NUMBER).
        $this->assertSame(3, $q()->select('customer_id')->distinct()->count());
        $page = $q()->select('customer_id')->distinct()->order_by('customer_id')->paginate(2, 2);
        $this->assertSame(3, $page->total);
        $this->assertSame([3], array_map('intval', array_values($page->items->pluck('customer_id'))));

        // pluck, value e when.
        $this->assertSame([1 => 'Acme', 2 => 'Beta', 3 => 'Cora'], array_map('strval', (new builder($this->pdo, $customers))->order_by('id')->pluck('name', 'id')));
        $this->assertSame('open', (string) $q()->where('total', '1500.00')->value('status'));
        $this->assertSame(2, $q()->when('open', fn (builder $b, $status) => $b->where('status', $status))->count());
    }

    #[DataProvider('live_drivers')]
    public function test_bulk_insert_and_walk_by_id(string $driver): void
    {
        $this->connect($driver);
        $this->create_table('live_ledger', [
            'id'      => $this->auto_id(),
            'account' => 'VARCHAR(10) NOT NULL',
            'amount'  => 'DECIMAL(15,2) NOT NULL',
        ]);

        $table = $this->table('live_ledger');
        $rows  = [];

        // Texto e número misturados na mesma coluna: no SQL Server isso quebraria
        // o VALUES de várias linhas se os tipos não fossem iguais.
        for ($i = 1; $i <= 5000; $i++) {
            $rows[] = ['account' => 'C' . ($i % 7), 'amount' => $i % 2 === 0 ? $i : number_format($i, 2, '.', '')];
        }

        $this->assertTrue((new builder($this->pdo, $table))->insert($rows));
        $this->assertSame(5000, (int) $this->pdo->query("SELECT COUNT(*) FROM {$table}")->fetchColumn());
        $this->assertSame('12502500.00', (new builder($this->pdo, $table))->sum('amount'));

        // chunk_by_id em blocos de 1000, sem OFFSET; a soma bate com o SUM.
        $pages = 0;
        $cents = 0;

        (new builder($this->pdo, $table))->chunk_by_id(1000, function ($items) use (&$pages, &$cents) {
            $pages++;

            foreach ($items as $item) {
                $cents += (int) round((float) $item->amount * 100);
            }
        });

        $this->assertSame(5, $pages);
        $this->assertSame(1250250000, $cents);

        // lazy_by_id com OR agrupado: (C1 OR C2) AND id > último.
        $count = 0;

        foreach ((new builder($this->pdo, $table))->where('account', 'C1')->or_where('account', 'C2')->lazy_by_id(300) as $item) {
            $this->assertContains($item->account, ['C1', 'C2']);
            $count++;
        }

        $this->assertSame(1430, $count);

        // Lote que falha no meio (chave repetida no 2º comando) não deixa nada gravado.
        $this->create_table('live_ledger_keys', ['code' => 'VARCHAR(20) NOT NULL PRIMARY KEY']);
        $keys  = $this->table('live_ledger_keys');
        $bad   = array_map(fn (int $i) => ['code' => "K{$i}"], range(1, 1500));
        $bad[] = ['code' => 'K1'];

        try {
            (new builder($this->pdo, $keys))->insert($bad);
            $this->fail('chave repetida deveria falhar');
        } catch (\PDOException) {
        }

        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM {$keys}")->fetchColumn());
        $this->assertFalse($this->pdo->inTransaction());
    }

    #[DataProvider('live_drivers')]
    public function test_repeated_import_does_not_duplicate(string $driver): void
    {
        $this->connect($driver);
        $this->create_table('live_products', [
            'id'         => $this->auto_id(),
            'sku'        => 'VARCHAR(30) NOT NULL UNIQUE',
            'name'       => 'VARCHAR(60) NOT NULL',
            'price'      => 'DECIMAL(15,2) NOT NULL',
            'stock'      => 'INT NOT NULL',
            'created_at' => $this->datetime_type() . ' NULL',
            'updated_at' => $this->datetime_type() . ' NULL',
        ]);

        live_product::$liveTable = $this->table('live_products');
        $table                   = live_product::$liveTable;

        $import = [];

        for ($i = 1; $i <= 1200; $i++) {
            $import[] = ['sku' => sprintf('SKU-%05d', $i), 'name' => "Produto {$i}", 'price' => '10.00', 'stock' => $i];
        }

        live_product::upsert($import, 'sku', ['name', 'price']);
        live_product::upsert($import, 'sku', ['name', 'price']);

        $this->assertSame(1200, (int) $this->pdo->query("SELECT COUNT(*) FROM {$table}")->fetchColumn());

        $this->pdo->exec("UPDATE {$table} SET created_at = '2020-01-01 00:00:00', updated_at = '2020-01-01 00:00:00'");

        // Segunda carga: preço muda, um produto novo, chave repetida na lista (vale a última).
        live_product::upsert([
            ['sku' => 'SKU-00001', 'name' => 'Cadeira', 'price' => '350.00', 'stock' => 999],
            ['sku' => 'SKU-09999', 'name' => 'Mesa', 'price' => '900.00', 'stock' => 3],
            ['sku' => 'SKU-00001', 'name' => 'Cadeira preta', 'price' => '399.90', 'stock' => 999],
        ], ['sku'], ['name', 'price']);

        $this->assertSame(1201, (int) $this->pdo->query("SELECT COUNT(*) FROM {$table}")->fetchColumn());

        $row = $this->pdo->query("SELECT name, price, stock, created_at, updated_at FROM {$table} WHERE sku = 'SKU-00001'")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('Cadeira preta', $row['name']);
        $this->assertSame('399.90', (string) $row['price']);
        $this->assertSame(1, (int) $row['stock'], 'stock fora da lista de atualização');
        $this->assertStringStartsWith('2020-01-01', (string) $row['created_at']);
        $this->assertStringStartsNotWith('2020-01-01', (string) $row['updated_at']);

        // Só inserir os novos ([]): o existente não muda.
        live_product::upsert([['sku' => 'SKU-00002', 'name' => 'Ignorado', 'price' => '1.00', 'stock' => 1]], 'sku', []);
        $this->assertSame('Produto 2', (string) $this->pdo->query("SELECT name FROM {$table} WHERE sku = 'SKU-00002'")->fetchColumn());

        // first_or_create / update_or_create pelo model.
        $found = live_product::first_or_create(['sku' => 'SKU-00003'], ['name' => 'Outro', 'price' => '1.00', 'stock' => 1]);
        $this->assertSame('Produto 3', $found->name);

        $new = live_product::first_or_create(['sku' => 'NOVO-1'], ['name' => 'Novo', 'price' => '5.00', 'stock' => 5]);
        $this->assertTrue($new->exists);
        $this->assertNotNull($new->id);

        $updated = live_product::update_or_create(['sku' => 'NOVO-1'], ['price' => '6.50']);
        $this->assertSame((int) $new->id, (int) $updated->id);
        $this->assertSame('6.50', (string) $this->pdo->query("SELECT price FROM {$table} WHERE sku = 'NOVO-1'")->fetchColumn());

        // Corrida: outra requisição grava o mesmo sku entre o SELECT e o INSERT.
        live_product::$beforeCreate = function () use ($table) {
            live_product::$beforeCreate = null;
            $this->pdo->exec("INSERT INTO {$table} (sku, name, price, stock) VALUES ('CORRIDA', 'Gravado antes', 1, 1)");
        };

        try {
            $raced = live_product::first_or_create(['sku' => 'CORRIDA'], ['name' => 'Minha tentativa', 'price' => '2.00', 'stock' => 2]);
        } finally {
            live_product::$beforeCreate = null;
        }

        $this->assertSame('Gravado antes', $raced->name);
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM {$table} WHERE sku = 'CORRIDA'")->fetchColumn());
    }

    /** live_customers e live_billing com os dados dos testes de relatório. */
    private function create_billing_tables(): void
    {
        $this->create_table('live_customers', [
            'id'      => 'INT PRIMARY KEY',
            'name'    => 'VARCHAR(50) NOT NULL',
            'segment' => 'VARCHAR(20) NOT NULL',
        ]);

        $this->create_table('live_billing', [
            'id'          => 'INT PRIMARY KEY',
            'customer_id' => 'INT NOT NULL',
            'status'      => 'VARCHAR(10) NOT NULL',
            'total'       => 'DECIMAL(15,2) NOT NULL',
            'quantity'    => 'INT NOT NULL',
            'issued_at'   => $this->datetime_type() . ' NOT NULL',
            'deleted_at'  => $this->datetime_type() . ' NULL',
        ]);

        (new builder($this->pdo, $this->table('live_customers')))->insert([
            ['id' => 1, 'name' => 'Acme', 'segment' => 'industria'],
            ['id' => 2, 'name' => 'Beta', 'segment' => 'varejo'],
            ['id' => 3, 'name' => 'Cora', 'segment' => 'varejo'],
        ]);

        $rows = [
            [1, 1, 'paid', '1000.25', 1, '2026-03-01 09:00:00', null],
            [2, 1, 'paid', '2000.25', 2, '2026-03-10 09:00:00', null],
            [3, 2, 'open', '1500.00', 3, '2026-03-20 09:00:00', null],
            [4, 2, 'paid', '200.00', 1, '2026-04-01 09:00:00', null],
            [5, 3, 'paid', '1000.00', 5, '2026-04-02 09:00:00', '2026-04-05 09:00:00'],
            [6, 1, 'open', '2000.00', 4, '2026-04-20 09:00:00', null],
            [7, 3, 'paid', '0.10', 1, '2026-04-03 09:00:00', null],
            [8, 3, 'paid', '0.20', 1, '2026-04-04 09:00:00', null],
        ];

        $columns = ['id', 'customer_id', 'status', 'total', 'quantity', 'issued_at', 'deleted_at'];

        (new builder($this->pdo, $this->table('live_billing')))->insert(array_map(fn (array $row) => array_combine($columns, $row), $rows));
    }

    // ─── 9. Escopos, has_many_through, polimórficas, encrypted e enum ───────

    #[DataProvider('live_drivers')]
    public function test_scopes_relations_and_casts_on_real_database(string $driver): void
    {
        $this->connect($driver);
        model::flush_model_cache();
        model::flush_morph_map();
        live_tenant::$company = 1;

        $this->create_table('live_sc_customers', [
            'id'         => 'INT PRIMARY KEY',
            'company_id' => 'INT NOT NULL',
            'name'       => 'VARCHAR(40) NOT NULL',
            'status'     => 'VARCHAR(10) NOT NULL',
            'priority'   => 'INT NULL',
            'document'   => $this->text_type() . ' NULL',
        ]);
        $this->create_table('live_sc_invoices', [
            'id'          => 'INT PRIMARY KEY',
            'company_id'  => 'INT NOT NULL',
            'customer_id' => 'INT NOT NULL',
            'total'       => 'INT NOT NULL',
            'deleted_at'  => $this->datetime_type() . ' NULL',
        ]);
        $this->create_table('live_sc_attachments', [
            'id'              => $this->auto_id(),
            'attachable_type' => 'VARCHAR(30) NULL',
            'attachable_id'   => 'INT NULL',
            'file_name'       => 'VARCHAR(40) NOT NULL',
        ]);
        $this->create_table('live_sc_departments', ['id' => 'INT PRIMARY KEY', 'name' => 'VARCHAR(30) NOT NULL']);
        $this->create_table('live_sc_employees', [
            'id'            => 'INT PRIMARY KEY',
            'department_id' => 'INT NOT NULL',
            'deleted_at'    => $this->datetime_type() . ' NULL',
        ]);
        $this->create_table('live_sc_entries', ['id' => 'INT PRIMARY KEY', 'employee_id' => 'INT NOT NULL', 'hours' => 'INT NOT NULL']);

        live_scoped_model::$tables = [
            live_sc_customer::class   => $this->table('live_sc_customers'),
            live_sc_invoice::class    => $this->table('live_sc_invoices'),
            live_sc_attachment::class => $this->table('live_sc_attachments'),
            live_sc_department::class => $this->table('live_sc_departments'),
            live_sc_employee::class   => $this->table('live_sc_employees'),
            live_sc_entry::class      => $this->table('live_sc_entries'),
        ];

        model::morph_map(['customer' => live_sc_customer::class, 'invoice' => live_sc_invoice::class]);

        try {
            (new builder($this->pdo, $this->table('live_sc_customers')))->insert([
                ['id' => 1, 'company_id' => 1, 'name' => 'Acme', 'status' => 'active', 'priority' => 2, 'document' => null],
                ['id' => 2, 'company_id' => 1, 'name' => 'Beta', 'status' => 'inactive', 'priority' => null, 'document' => null],
                ['id' => 3, 'company_id' => 1, 'name' => 'Cora', 'status' => 'active', 'priority' => 1, 'document' => null],
                ['id' => 4, 'company_id' => 2, 'name' => 'Delta', 'status' => 'active', 'priority' => null, 'document' => null],
            ]);
            (new builder($this->pdo, $this->table('live_sc_invoices')))->insert([
                ['id' => 10, 'company_id' => 1, 'customer_id' => 1, 'total' => 100, 'deleted_at' => null],
                ['id' => 11, 'company_id' => 1, 'customer_id' => 1, 'total' => 200, 'deleted_at' => null],
                ['id' => 12, 'company_id' => 1, 'customer_id' => 1, 'total' => 999, 'deleted_at' => '2026-01-01 00:00:00'],
                ['id' => 13, 'company_id' => 2, 'customer_id' => 1, 'total' => 5000, 'deleted_at' => null],
                ['id' => 14, 'company_id' => 1, 'customer_id' => 2, 'total' => 300, 'deleted_at' => null],
            ]);

            // Escopo global: leitura, OR que não escapa, paginação (ROW_NUMBER no SQL Server).
            $this->assertSame(3, live_sc_customer::query()->count());
            $this->assertNull(live_sc_customer::find(4));
            $this->assertSame(['Acme'], live_sc_customer::where('name', 'Acme')->or_where('name', 'Delta')->get()->pluck('name'));
            $page = live_sc_customer::query()->order_by('name')->paginate(2, 2);
            $this->assertSame(3, $page->total);
            $this->assertSame(['Cora'], $page->items->pluck('name'));
            $this->assertSame(4, live_sc_customer::without_global_scope('company')->count());
            $this->assertSame(600, live_sc_invoice::query()->sum('total'));

            // where_has, eager e with_count com o escopo e o soft delete do relacionado.
            $this->assertSame([], live_sc_customer::where_has('invoices', fn ($q) => $q->where('total', '>', 1000))->get()->pluck('name'));
            $customers = live_sc_customer::query()->with('invoices')->with_count('invoices')->order_by('id')->get();
            $this->assertSame([2, 1, 0], array_map(fn ($c) => $c->invoices_count, $customers->get_items()));
            $this->assertSame([2, 1, 0], array_map(fn ($c) => count($c->invoices->get_items()), $customers->get_items()));
            $this->assertSame(['Acme', 'Cora'], live_sc_customer::active()->order_by('id')->get()->pluck('name'));

            // chunk_by_id com escopo e OR (TOP N no SQL Server).
            $seen = [];
            live_sc_customer::where('status', 'active')->or_where('id', 4)->chunk_by_id(1, function ($rows) use (&$seen) {
                $seen[] = $rows->first()->name;
            });
            $this->assertSame(['Acme', 'Cora'], $seen);

            // Polimórfica: create pela relação, eager de morph_many e de morph_to.
            live_sc_customer::find(1)->attachments()->create(['file_name' => 'contrato.pdf']);
            live_sc_customer::find(3)->attachments()->create(['file_name' => 'proposta.pdf']);
            live_sc_invoice::find(10)->attachments()->create(['file_name' => 'nota.xml']);
            $this->assertSame('customer', (string) $this->pdo->query('SELECT attachable_type FROM ' . $this->table('live_sc_attachments') . " WHERE file_name = 'contrato.pdf'")->fetchColumn());

            $withFiles = live_sc_customer::query()->with('attachments')->with_count('attachments')->order_by('id')->get();
            $this->assertSame([['contrato.pdf'], [], ['proposta.pdf']], array_map(fn ($c) => $c->attachments->pluck('file_name'), $withFiles->get_items()));
            $this->assertSame([1, 0, 1], array_map(fn ($c) => $c->attachments_count, $withFiles->get_items()));

            $owners = live_sc_attachment::query()->with('attachable')->order_by('id')->get();
            $this->assertSame(['Acme', 'Cora', 100], array_map(fn ($a) => $a->attachable->name ?? (int) $a->attachable->total, $owners->get_items()));

            // has_many_through com soft delete do meio.
            (new builder($this->pdo, $this->table('live_sc_departments')))->insert([['id' => 1, 'name' => 'Financeiro'], ['id' => 2, 'name' => 'TI']]);
            (new builder($this->pdo, $this->table('live_sc_employees')))->insert([
                ['id' => 100, 'department_id' => 1, 'deleted_at' => null],
                ['id' => 101, 'department_id' => 2, 'deleted_at' => '2026-02-01 00:00:00'],
            ]);
            (new builder($this->pdo, $this->table('live_sc_entries')))->insert([
                ['id' => 1, 'employee_id' => 100, 'hours' => 8], ['id' => 2, 'employee_id' => 100, 'hours' => 4], ['id' => 3, 'employee_id' => 101, 'hours' => 9],
            ]);

            $departments = live_sc_department::query()->with('entries')->with_count('entries')->order_by('id')->get();
            $this->assertSame([2, 0], array_map(fn ($d) => $d->entries_count, $departments->get_items()));
            $this->assertSame([12, 0], array_map(fn ($d) => (int) array_sum($d->entries->pluck('hours')), $departments->get_items()));
            $this->assertSame(['Financeiro'], live_sc_department::where_has('entries', fn ($q) => $q->where('hours', '>', 5))->get()->pluck('name'));
            $this->assertSame(12, live_sc_department::find(1)->entries()->sum('hours'));

            // encrypted e enum no banco real.
            $acme           = live_sc_customer::find(1);
            $acme->document = '12.345.678/0001-99';
            $acme->status   = live_customer_status::inactive;
            $acme->save();

            $raw = $this->pdo->query('SELECT document, status FROM ' . $this->table('live_sc_customers') . ' WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
            $this->assertStringNotContainsString('12.345', (string) $raw['document']);
            $this->assertSame('inactive', (string) $raw['status']);

            $fresh = live_sc_customer::find(1);
            $this->assertSame('12.345.678/0001-99', $fresh->document);
            $this->assertSame(live_customer_status::inactive, $fresh->status);
            $this->assertSame(live_priority::high, $fresh->priority);
            $this->assertSame(['Beta', 'Acme'], live_sc_customer::where('status', live_customer_status::inactive)->order_by('name', 'DESC')->get()->pluck('name'));
        } finally {
            model::flush_morph_map();
            model::flush_model_cache();
        }
    }

    // ─── Ajudantes ──────────────────────────────────────────────────────────

    /**
     * queue_jobs e queue_failed_jobs como no skeleton. Os nomes são fixos (o driver
     * usa esses): no SQL Server, se já existirem no banco de teste, o teste é pulado.
     */
    private function create_queue_tables(): void
    {
        if ($this->driver === 'sqlsrv') {
            $exists = $this->pdo->query("SELECT COUNT(*) FROM sys.tables WHERE name IN ('queue_jobs', 'queue_failed_jobs')")->fetchColumn();

            if ((int) $exists > 0) {
                $this->markTestSkipped('O banco de teste do SQL Server já tem queue_jobs/queue_failed_jobs.');
            }
        }

        $date = match ($this->driver) {
            'sqlsrv' => 'DATETIME2',
            'pgsql'  => 'TIMESTAMP',
            default  => 'DATETIME',
        };
        // Mesmos tipos da migration do skeleton (long_text): LONGTEXT no MySQL.
        $text = match ($this->driver) {
            'sqlsrv' => 'NVARCHAR(MAX)',
            'mysql'  => 'LONGTEXT',
            default  => 'TEXT',
        };
        $create = $this->driver === 'sqlsrv' ? 'CREATE TABLE' : 'CREATE TEMPORARY TABLE';

        $this->pdo->exec("{$create} queue_jobs (
            id {$this->auto_id()},
            queue VARCHAR(100) NOT NULL DEFAULT 'default',
            signature VARCHAR(255) NULL,
            payload {$text} NOT NULL,
            attempts INT NOT NULL DEFAULT 0,
            reserved_at {$date} NULL,
            available_at {$date} NOT NULL,
            created_at {$date} NOT NULL,
            last_error {$text} NULL
        )");

        $this->pdo->exec("{$create} queue_failed_jobs (
            id {$this->auto_id()},
            queue VARCHAR(100) NOT NULL,
            payload {$text} NOT NULL,
            exception {$text} NOT NULL,
            failed_at {$date} NOT NULL
        )");

        if ($this->driver === 'sqlsrv') {
            $this->created[] = 'queue_jobs';
            $this->created[] = 'queue_failed_jobs';
        }
    }
    // ─── 10. Validação de formulário de empresa ─────────────────────────────

    #[DataProvider('live_drivers')]
    public function test_validator_exists_and_unique_on_real_database(string $driver): void
    {
        $this->connect($driver);

        $this->create_table('live_val_customers', [
            'id'         => 'INT PRIMARY KEY',
            'company_id' => 'INT NOT NULL',
            'document'   => 'VARCHAR(20) NOT NULL',
            'active'     => $this->bool_type() . ' NOT NULL',
        ]);

        $table = $this->table('live_val_customers');
        $this->pdo->exec("INSERT INTO {$table} (id, company_id, document, active) VALUES
            (1, 1, '11222333000181', 1), (2, 1, '12ABC34501DE35', 0), (3, 2, '11444777000161', 1)");

        $check = fn (array $data, array $rules) => \MUCRM\engine\support\validator::validate($data, $rules)->errors();

        // unique: novo documento passa; repetido falha; na edição o próprio registro não conta.
        $this->assertSame([], $check(['document' => '99888777000100'], ['document' => "unique:{$table},document"]));
        $this->assertSame(['document'], array_keys($check(['document' => '11222333000181'], ['document' => "unique:{$table},document"])));
        $this->assertSame([], $check(['document' => '11222333000181'], ['document' => "unique:{$table},document,1,id"]));
        $this->assertSame(['document'], array_keys($check(['document' => '11222333000181'], ['document' => "unique:{$table},document,2,id"])));
        // Par extra (coluna, valor): único só dentro da empresa 2.
        $this->assertSame([], $check(['document' => '11222333000181'], ['document' => "unique:{$table},document,,id,company_id,2"]));

        // exists com coluna extra true/false (BIT, TINYINT, SMALLINT).
        $this->assertSame([], $check(['customer_id' => '1'], ['customer_id' => "required|exists:{$table},id,active,true"]));
        $this->assertSame(['customer_id'], array_keys($check(['customer_id' => '2'], ['customer_id' => "required|exists:{$table},id,active,true"])));
        $this->assertSame([], $check(['customer_id' => '2'], ['customer_id' => "exists:{$table},id,active,false"]));
        $this->assertSame(['customer_id'], array_keys($check(['customer_id' => '9'], ['customer_id' => "exists:{$table},id"])));

        // Lista de itens contra o banco, com CNPJ alfanumérico.
        $errors = $check(
            ['items' => [['customer' => '12ABC34501DE35'], ['customer' => '00000000000000']]],
            ['items.*.customer' => "required|cnpj|exists:{$table},document"]
        );
        $this->assertSame(['items.1.customer'], array_keys($errors));
    }

    // ─── 11. E-mail completo ────────────────────────────────────────────────

    #[DataProvider('live_drivers')]
    public function test_invoice_mail_with_pdf_through_real_queue(string $driver): void
    {
        $this->connect($driver);
        $this->create_queue_tables();

        $previousMail = config('system.mail');
        $previousKey  = config('system.app_key');
        config::set('system.app_key', 'test-key-live-mail');
        config::set('system.mail', ['driver' => 'array', 'from' => ['address' => 'nao-responda@empresa.com.br', 'name' => 'Empresa']]);

        connection::swap_for_test($this->pdo);
        queue::set_driver(new database_queue());
        \MUCRM\engine\mail\drivers\array_driver::flush();

        try {
            // PDF de 300 KB: o payload em base64 passa de 400 KB (precisa de LONGTEXT/NVARCHAR(MAX)).
            $pdf = "%PDF-1.4\n" . random_bytes(300 * 1024) . "\n%%EOF";

            $this->assertTrue(\MUCRM\engine\mail\mailer::queue(
                ['cliente@mercadosol.com.br' => 'Mercado Sol'],
                new live_invoice_mail('2026-0077', $pdf)
            ));

            $size = (int) $this->pdo->query('SELECT ' . ($driver === 'sqlsrv' ? 'DATALENGTH' : 'LENGTH') . '(payload) FROM queue_jobs')->fetchColumn();
            $this->assertGreaterThan(400 * 1024, $size);

            (new worker('default'))->run();

            $sent = \MUCRM\engine\mail\drivers\array_driver::messages();
            $this->assertCount(1, $sent);
            $this->assertSame($pdf, \MUCRM\engine\mail\message::attachment_content($sent[0]->attachments[0]));
            $this->assertSame('financeiro@empresa.com.br', $sent[0]->bcc[0]['address']);
            $this->assertSame('Fatura 2026-0077 — Mercado Sol', $sent[0]->subject);
            $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM queue_jobs')->fetchColumn());
            $this->assertSame(0, failed_jobs::count());
        } finally {
            queue::set_driver(null);
            config::set('system.mail', $previousMail);
            config::set('system.app_key', $previousKey);
            \MUCRM\engine\mail\drivers\array_driver::flush();
        }
    }

    // ─── 12. CSV em stream ──────────────────────────────────────────────────

    #[DataProvider('live_drivers')]
    public function test_csv_report_streams_from_real_database(string $driver): void
    {
        $this->connect($driver);
        $this->create_table('live_invoices', [
            'id'       => $this->auto_id(),
            'number'   => 'VARCHAR(20) NOT NULL',
            'customer' => 'VARCHAR(80) NOT NULL',
            'total'    => 'DECIMAL(15,2) NOT NULL',
        ]);

        $table = $this->table('live_invoices');
        $rows  = [];

        for ($i = 1; $i <= 30000; $i++) {
            $rows[] = ['number' => 'F-2026-' . $i, 'customer' => 'Cliente ' . ($i % 97) . ', Ltda', 'total' => number_format($i / 10, 2, '.', '')];
        }

        (new builder($this->pdo, $table))->insert($rows);
        $rows = null;

        $response = res()->csv((new builder($this->pdo, $table))->lazy_by_id(1000), 'faturas.csv', [
            'number'   => 'Número',
            'customer' => 'Cliente',
            'total'    => 'Total',
        ], ['delimiter' => ';']);

        $lines   = 0;
        $first   = '';
        $last    = '';
        $before  = memory_get_usage();
        $highest = 0;

        ob_start(function (string $chunk) use (&$lines, &$first, &$last, $before, &$highest): string {
            $lines  += substr_count($chunk, "\r\n");
            $first   = $first === '' ? $chunk : $first;
            $last    = $chunk !== '' ? $chunk : $last;
            $highest = max($highest, memory_get_usage() - $before);

            return '';
        }, 32768);

        $response->send();
        ob_end_clean();

        $this->assertSame(30001, $lines);
        $this->assertStringStartsWith("Número;Cliente;Total\r\nF-2026-1;\"Cliente 1, Ltda\";0.10\r\n", $first);
        $this->assertStringEndsWith("F-2026-30000;\"Cliente 27, Ltda\";3000.00\r\n", $last);
        $this->assertLessThan(4 * 1024 * 1024, $highest, 'a memória cresceu com o tamanho do relatório');
    }

    // ─── 13. Rotação da APP_KEY ─────────────────────────────────────────────

    #[DataProvider('live_drivers')]
    public function test_key_rotation_keeps_queued_jobs_and_encrypted_columns(string $driver): void
    {
        $this->connect($driver);
        $this->create_queue_tables();
        $this->create_table('live_employees', [
            'id'       => $this->auto_id(),
            'name'     => 'VARCHAR(60) NOT NULL',
            'document' => $this->text_type() . ' NULL',
        ]);

        $previousKey  = config('system.app_key');
        $previousList = config('system.previous_keys');
        config::set('system.app_key', 'chave-de-2025-live');
        config::set('system.previous_keys', '');

        connection::swap_for_test($this->pdo);
        queue::set_driver(new database_queue());
        worker_probe::reset();

        $table = $this->table('live_employees');

        try {
            // Antes da troca: job na fila e documento cifrado no banco.
            $this->assertTrue(queue::push(new recorded_job(['name' => 'folha-de-pagamento'])));
            (new builder($this->pdo, $table))->insert(['name' => 'Ana', 'document' => \MUCRM\engine\support\crypt::encrypt_string('123.456.789-09')]);

            // key:rotate: chave nova, a antiga nas anteriores.
            config::set('system.app_key', 'chave-de-2026-live');
            config::set('system.previous_keys', 'chave-de-2025-live');

            $this->assertTrue(queue::push(new recorded_job(['name' => 'ferias'])));

            (new worker('default'))->run();

            $this->assertSame(['folha-de-pagamento', 'ferias'], worker_probe::$ran);
            $this->assertSame(0, failed_jobs::count());

            $stored = (string) $this->pdo->query("SELECT document FROM {$table} WHERE name = 'Ana'")->fetchColumn();
            $this->assertSame('123.456.789-09', \MUCRM\engine\support\crypt::decrypt_string($stored));
            $this->assertFalse(\MUCRM\engine\support\crypt::is_current($stored));

            // Regravado: sai com a chave nova e abre sem a antiga.
            $stmt = $this->pdo->prepare("UPDATE {$table} SET document = ? WHERE name = 'Ana'");
            $stmt->execute([\MUCRM\engine\support\crypt::reencrypt($stored)]);

            config::set('system.previous_keys', '');

            $again = (string) $this->pdo->query("SELECT document FROM {$table} WHERE name = 'Ana'")->fetchColumn();
            $this->assertTrue(\MUCRM\engine\support\crypt::is_current($again));
            $this->assertSame('123.456.789-09', \MUCRM\engine\support\crypt::decrypt_string($again));
        } finally {
            queue::set_driver(null);
            config::set('system.app_key', $previousKey);
            config::set('system.previous_keys', $previousList);
        }
    }

    private function connect(string $driver): void
    {
        $prefix = 'MUCRM_TEST_' . strtoupper($driver);
        $dsn    = getenv("{$prefix}_DSN");

        if (!$dsn) {
            $this->markTestSkipped("Defina {$prefix}_DSN para testar contra um {$driver} real.");
        }

        if (!in_array($driver, PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped("A extensão pdo_{$driver} não está carregada.");
        }

        $this->driver = $driver;
        $this->pdo    = new PDO(
            $dsn,
            getenv("{$prefix}_USER") ?: null,
            getenv("{$prefix}_PASS") ?: null,
            connection::pdo_options($driver, 30)
        );

        container::set('db', $this->pdo);
    }

    /** Nome real da tabela: único por execução no SQL Server. */
    private function table(string $name): string
    {
        static $suffix = null;
        $suffix ??= bin2hex(random_bytes(4));

        return $this->driver === 'sqlsrv' ? "mucrm_t_{$name}_{$suffix}" : $name;
    }

    /** @param array<string, string> $columns */
    private function create_table(string $name, array $columns): void
    {
        $cols = [];

        foreach ($columns as $column => $type) {
            $cols[] = "{$column} {$type}";
        }

        $create = match ($this->driver) {
            'sqlsrv' => 'CREATE TABLE',
            default  => 'CREATE TEMPORARY TABLE',
        };

        $this->pdo->exec("{$create} {$this->table($name)} (" . implode(', ', $cols) . ')');

        if ($this->driver === 'sqlsrv') {
            $this->created[] = $this->table($name);
        }
    }

    private function auto_id(): string
    {
        return match ($this->driver) {
            'sqlsrv' => 'INT IDENTITY(1,1) PRIMARY KEY',
            'pgsql'  => 'SERIAL PRIMARY KEY',
            default  => 'INT AUTO_INCREMENT PRIMARY KEY',
        };
    }

    private function datetime_type(): string
    {
        return $this->driver === 'pgsql' ? 'TIMESTAMP' : 'DATETIME';
    }

    private function text_type(): string
    {
        return $this->driver === 'sqlsrv' ? 'NVARCHAR(MAX)' : 'TEXT';
    }

    private function bool_type(): string
    {
        return match ($this->driver) {
            'sqlsrv' => 'BIT',
            'pgsql'  => 'SMALLINT',
            default  => 'TINYINT(1)',
        };
    }
}

class live_site_customer extends model
{
    protected string $table = 'live_site';
    protected bool $timestamps = false;
    protected $fillable = ['name'];
}

class live_erp_customer extends model
{
    public static string $liveTable = 'live_erp';

    protected ?string $connection = 'erp';
    protected string $table = 'live_erp';
    protected bool $timestamps = false;
    protected $fillable = ['name'];

    public function __construct(array $attributes = [], bool $exists = false)
    {
        $this->table = static::$liveTable;

        parent::__construct($attributes, $exists);
    }
}

class live_billing extends model
{
    use soft_deletes;

    public static string $liveTable = 'live_billing';

    protected string $table = 'live_billing';
    protected bool $timestamps = false;
    protected $fillable = ['customer_id', 'status', 'total'];

    public function __construct(array $attributes = [], bool $exists = false)
    {
        $this->table = static::$liveTable;

        parent::__construct($attributes, $exists);
    }
}

class live_product extends model
{
    public static string $liveTable = 'live_products';

    /** @var \Closure|null Roda antes do INSERT (simula concorrência). */
    public static ?\Closure $beforeCreate = null;

    protected string $table = 'live_products';
    protected $fillable = ['sku', 'name', 'price', 'stock'];

    public function __construct(array $attributes = [], bool $exists = false)
    {
        $this->table = static::$liveTable;

        parent::__construct($attributes, $exists);
    }

    protected static function booted(): void
    {
        static::creating(function () {
            if (static::$beforeCreate !== null) {
                (static::$beforeCreate)();
            }
        });
    }
}

final class live_tenant
{
    public static int $company = 1;
}

enum live_customer_status: string
{
    case active   = 'active';
    case inactive = 'inactive';
}

enum live_priority: int
{
    case low  = 1;
    case high = 2;
}

/** Model com a tabela do teste (nome único no SQL Server). */
abstract class live_scoped_model extends model
{
    /** @var array<string, string> classe => tabela real */
    public static array $tables = [];

    protected bool $timestamps = false;
    protected array $guarded = [];

    public function __construct(array $attributes = [], bool $exists = false)
    {
        $this->table = static::$tables[static::class] ?? $this->table;

        parent::__construct($attributes, $exists);
    }
}

class live_sc_customer extends live_scoped_model
{
    protected string $table = 'live_sc_customers';
    protected $casts = ['status' => live_customer_status::class, 'priority' => live_priority::class, 'document' => 'encrypted'];

    protected static function booted(): void
    {
        static::add_global_scope('company', fn (builder $q) => $q->where('company_id', live_tenant::$company));
    }

    public function scope_active(builder $query): void
    {
        $query->where('status', live_customer_status::active);
    }

    public function invoices()
    {
        return $this->has_many(live_sc_invoice::class, 'customer_id', 'id');
    }

    public function attachments()
    {
        return $this->morph_many(live_sc_attachment::class, 'attachable');
    }
}

class live_sc_invoice extends live_scoped_model
{
    use soft_deletes;

    protected string $table = 'live_sc_invoices';

    protected static function booted(): void
    {
        static::add_global_scope('company', fn (builder $q) => $q->where('company_id', live_tenant::$company));
    }

    public function attachments()
    {
        return $this->morph_many(live_sc_attachment::class, 'attachable');
    }
}

class live_sc_attachment extends live_scoped_model
{
    protected string $table = 'live_sc_attachments';

    public function attachable()
    {
        return $this->morph_to('attachable');
    }
}

class live_sc_department extends live_scoped_model
{
    protected string $table = 'live_sc_departments';

    public function entries()
    {
        return $this->has_many_through(live_sc_entry::class, live_sc_employee::class, 'department_id', 'employee_id');
    }
}

class live_sc_employee extends live_scoped_model
{
    use soft_deletes;

    protected string $table = 'live_sc_employees';
}

class live_sc_entry extends live_scoped_model
{
    protected string $table = 'live_sc_entries';
}

class live_invoice extends model
{
    public static string $liveTable = 'live_invoices';

    protected string $table = 'live_invoices';
    protected bool $timestamps = false;
    protected $fillable = ['total', 'meta', 'paid'];
    protected $casts = ['total' => 'decimal:2', 'meta' => 'json', 'paid' => 'bool'];

    public function __construct(array $attributes = [], bool $exists = false)
    {
        $this->table = static::$liveTable;

        parent::__construct($attributes, $exists);
    }
}

/** Fatura do teste de e-mail pela fila real. */
class live_invoice_mail extends \MUCRM\engine\mail\mail
{
    public function __construct(private string $number, string $pdf)
    {
        $this->bcc('financeiro@empresa.com.br')->attach_data($pdf, "fatura-{$number}.pdf", 'application/pdf');
    }

    public function view(): string
    {
        return 'mails.invoice';
    }

    public function subject(): string
    {
        return "Fatura {$this->number} — Mercado Sol";
    }

    public function data(): array
    {
        return [];
    }

    public function render(): string
    {
        return "<p>Segue a fatura {$this->number}.</p>";
    }
}
