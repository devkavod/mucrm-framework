<?php

namespace MUCRM\Tests\database;

use MUCRM\engine\database\connection;
use MUCRM\engine\database\connection_proxy;
use MUCRM\engine\database\migrations\migration_lock;
use MUCRM\engine\database\migrations\migrator;
use MUCRM\engine\database\migrations\migrator_exception;
use MUCRM\engine\schema\blueprint;
use MUCRM\engine\schema\schema;
use MUCRM\Tests\support\any_database;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * O que só um servidor de verdade mostra: deadlock, trava entre dois servidores, migrate:fresh
 * e mudanças de tabela. Cada teste cria o seu banco mucrm_t_* e o apaga no fim.
 */
class server_behavior_live_test extends TestCase
{
    use any_database {
        tearDown as private drop_database;
    }

    /** @var resource|null */
    private $rival = null;

    private string $folder = '';

    protected function tearDown(): void
    {
        if (is_resource($this->rival)) {
            proc_terminate($this->rival);
            proc_close($this->rival);
        }

        connection_proxy::pretend(null);
        $this->drop_database();

        if ($this->folder !== '') {
            array_map('unlink', glob($this->folder . '/*.php') ?: []);
            rmdir($this->folder);
        }
    }

    // Deadlock

    #[DataProvider('real_databases')]
    public function test_deadlock_in_an_inner_transaction_never_saves_half(string $driver): void
    {
        $db     = $this->accounts($driver);
        $failed = false;
        $caught = false;

        try {
            $db->transaction(function () use ($db, &$caught): void {
                $db->statement("INSERT INTO entries (name) VALUES ('before')");
                $db->statement("UPDATE accounts SET name = 'mine' WHERE id = 1");
                $this->start_rival();

                try {
                    $db->transaction(fn () => $db->statement("UPDATE accounts SET name = 'mine' WHERE id = 2"));
                } catch (\Throwable $e) {
                    $caught = $db::caused_by_deadlock($e, $this->driver);
                }

                // O código segue como se nada tivesse acontecido.
                $db->statement("INSERT INTO entries (name) VALUES ('after')");
            });
        } catch (\Throwable) {
            $failed = true;
        }

        $this->assertTrue($caught, 'O deadlock precisa ter acontecido.');

        // O PostgreSQL desfaz só a transação de dentro, e a de fora continua inteira. Nos outros, o
        // banco desfaz tudo, e a de fora precisa falhar em vez de gravar só o "after".
        $this->assertSame($driver !== 'pgsql', $failed);
        $this->assertSame($driver === 'pgsql' ? ['before', 'after'] : [], $this->column('SELECT name FROM entries ORDER BY id'));
        $this->assertSame(0, $db->transaction_level());
    }

    #[DataProvider('real_databases')]
    public function test_deadlock_runs_the_transaction_again(string $driver): void
    {
        $db   = $this->accounts($driver);
        $runs = 0;
        $done = 0;

        $db->transaction(function () use ($db, &$runs, &$done): void {
            $runs++;
            $db->statement("INSERT INTO entries (name) VALUES ('order')");
            $db->statement("UPDATE accounts SET name = 'mine' WHERE id = 1");

            if ($runs === 1) {
                $this->start_rival();
            }

            $db->statement("UPDATE accounts SET name = 'mine' WHERE id = 2");
            connection::after_commit(function () use (&$done): void {
                $done++;
            });
        }, 5);

        $this->assertGreaterThan(1, $runs);
        $this->assertSame(1, $done);
        $this->assertSame(['order'], $this->column('SELECT name FROM entries'));
        $this->assertSame(['mine', 'mine'], $this->column('SELECT name FROM accounts WHERE id <= 2 ORDER BY id'));
    }

    #[DataProvider('real_databases')]
    public function test_error_after_the_commit_keeps_the_data_and_does_not_repeat(string $driver): void
    {
        $db   = $this->accounts($driver);
        $runs = 0;

        try {
            $db->transaction(function () use ($db, &$runs): void {
                $runs++;
                $db->statement("INSERT INTO entries (name) VALUES ('order')");
                connection::after_commit(static fn () => throw new \RuntimeException('deadlock'));
            }, 3);
            $this->fail('O erro precisa chegar a quem chamou.');
        } catch (\RuntimeException $e) {
            $this->assertSame('deadlock', $e->getMessage());
        }

        $this->assertSame(1, $runs);
        $this->assertSame(['order'], $this->column('SELECT name FROM entries'));
    }

    // Migrations

    #[DataProvider('real_databases')]
    public function test_a_second_server_does_not_migrate_at_the_same_time(string $driver): void
    {
        $this->open($driver, 'lock');
        $first  = $this->pdo;
        $second = $this->live_second_pdo();
        $lock   = migration_lock::acquire();

        connection::swap_for_test($second);

        try {
            migration_lock::acquire();
            $this->fail('O segundo servidor precisa esperar.');
        } catch (migrator_exception $e) {
            $this->assertStringContainsString('Outro processo', $e->getMessage());
        }

        $lock->release();
        migration_lock::acquire()->release();
        $this->assertNotNull($first);
    }

    #[DataProvider('real_databases')]
    public function test_fresh_drops_and_creates_only_the_tables_of_the_migrations(string $driver): void
    {
        $this->open($driver, 'fresh');
        $this->migrations();

        $this->migrator()->run();
        $this->pdo->exec('CREATE TABLE other_system (id INT PRIMARY KEY)');
        $this->pdo->exec('INSERT INTO other_system VALUES (7)');
        $this->pdo->exec("INSERT INTO cities (name) VALUES ('Recife')");
        $this->pdo->exec('INSERT INTO customers (city_id) VALUES (1)');

        // Só mostra: os dados continuam.
        $this->migrator()->pretend()->fresh();
        connection_proxy::pretend(null);
        $this->assertSame('1', $this->value('SELECT COUNT(*) FROM customers'));

        // customers é mais antiga e aponta para cities, que é mais nova.
        $this->migrator()->fresh();

        $this->assertSame('0', $this->value('SELECT COUNT(*) FROM customers'));
        $this->assertSame('0', $this->value('SELECT COUNT(*) FROM cities'));
        $this->assertSame('7', $this->value('SELECT id FROM other_system'));
        $this->assertSame([], $this->migrator()->pending());

        // A chave estrangeira foi criada de novo.
        $this->expectException(\PDOException::class);
        $this->pdo->exec('INSERT INTO customers (city_id) VALUES (99)');
    }

    #[DataProvider('real_databases')]
    public function test_rollback_and_run_again(string $driver): void
    {
        $this->open($driver, 'back');
        $this->migrations();

        $this->migrator()->run();
        $this->assertTrue(schema::has_table('customers'));

        $this->migrator()->reset();
        $this->assertFalse(schema::has_table('customers'));
        $this->assertFalse(schema::has_table('cities'));

        $this->migrator()->run();
        $this->assertTrue(schema::has_table('cities'));
    }

    // Tabelas

    #[DataProvider('real_databases')]
    public function test_change_keeps_the_data(string $driver): void
    {
        $this->open($driver, 'change');

        schema::create('orders', function (blueprint $table): void {
            $table->id();
            $table->string('status', 10)->default('new');
            $table->integer('amount');
        });

        $this->pdo->exec("INSERT INTO orders (status, amount) VALUES ('paid', 5)");

        schema::table('orders', function (blueprint $table): void {
            $table->string('status', 40)->nullable()->default('waiting')->change();
        });
        schema::table('orders', function (blueprint $table): void {
            $table->big_integer('amount')->change();
        });

        $this->assertSame('paid', $this->value('SELECT status FROM orders'));

        $long = str_repeat('x', 40);
        $this->pdo->exec("INSERT INTO orders (status, amount) VALUES ('{$long}', 5000000000)");
        $this->pdo->exec('INSERT INTO orders (status, amount) VALUES (NULL, 1)');
        $this->pdo->exec('INSERT INTO orders (amount) VALUES (2)');

        $this->assertSame('5000000000', $this->value("SELECT amount FROM orders WHERE status = '{$long}'"));
        $this->assertSame('1', $this->value('SELECT COUNT(*) FROM orders WHERE status IS NULL'));
        $this->assertSame('waiting', $this->value('SELECT status FROM orders WHERE amount = 2'));
    }

    #[DataProvider('real_databases')]
    public function test_enum_change_accepts_the_new_values(string $driver): void
    {
        $this->open($driver, 'enum');

        schema::create('orders', function (blueprint $table): void {
            $table->id();
            $table->enum('status', ['new', 'paid'])->default('new');
        });

        $this->pdo->exec("INSERT INTO orders (status) VALUES ('paid')");

        schema::table('orders', function (blueprint $table): void {
            $table->enum('status', ['new', 'paid', 'cancelled'])->default('paid')->change();
        });

        $this->pdo->exec("INSERT INTO orders (status) VALUES ('cancelled')");
        $this->assertSame(['paid', 'cancelled'], $this->column('SELECT status FROM orders ORDER BY id'));

        $this->expectException(\PDOException::class);
        $this->pdo->exec("INSERT INTO orders (status) VALUES ('nothing')");
    }

    #[DataProvider('real_databases')]
    public function test_restrict_blocks_the_delete_until_the_key_is_dropped(string $driver): void
    {
        $this->open($driver, 'restrict');

        schema::create('plans', function (blueprint $table): void {
            $table->id();
        });
        schema::create('customers', function (blueprint $table): void {
            $table->id();
            $table->string('email', 80);
            $table->foreign_id('plan_id')->constrained('plans')->restrict_on_delete();
            $table->index('email', 'customers_by_email');
        });

        $this->pdo->exec($this->is_sql_server() ? 'INSERT INTO plans DEFAULT VALUES' : 'INSERT INTO plans (id) VALUES (1)');
        $this->pdo->exec("INSERT INTO customers (email, plan_id) VALUES ('ana@empresa.com', 1)");

        try {
            $this->pdo->exec('DELETE FROM plans');
            $this->fail('O plano tem clientes: o banco precisa recusar.');
        } catch (\PDOException) {
            $this->assertSame('1', $this->value('SELECT COUNT(*) FROM plans'));
        }

        schema::table('customers', function (blueprint $table): void {
            $table->drop_foreign(['plan_id']);
        });
        schema::table('customers', function (blueprint $table): void {
            $table->drop_index('customers_by_email');
        });

        $this->pdo->exec('DELETE FROM plans');
        $this->assertSame('0', $this->value('SELECT COUNT(*) FROM plans'));
    }

    #[DataProvider('real_databases')]
    public function test_drop_primary_without_its_name(string $driver): void
    {
        $this->open($driver, 'primary');

        schema::create('settings', function (blueprint $table): void {
            $table->string('name', 50);
            $table->primary('name');
        });
        $this->pdo->exec("INSERT INTO settings (name) VALUES ('color')");

        schema::table('settings', function (blueprint $table): void {
            $table->drop_primary();
        });

        // Sem a chave primária, o mesmo nome pode se repetir.
        $this->pdo->exec("INSERT INTO settings (name) VALUES ('color')");
        $this->assertSame('2', $this->value('SELECT COUNT(*) FROM settings'));
    }

    // Apoio

    private function accounts(string $driver): connection_proxy
    {
        $db = $this->open($driver, 'lockrow');
        $this->make_table('accounts', ['name VARCHAR(20)']);
        $this->make_table('entries', ['name VARCHAR(20)']);

        for ($i = 0; $i < 30; $i++) {
            $this->pdo->exec("INSERT INTO accounts (name) VALUES ('start')");
        }

        // O banco escolhe quem perde o deadlock: aqui, sempre este lado.
        if ($this->is_sql_server()) {
            $this->pdo->exec('SET DEADLOCK_PRIORITY LOW');
        } elseif ($driver === 'pgsql') {
            $this->pdo->exec("SET deadlock_timeout = '200ms'");
        }

        return $db;
    }

    /** Abre o outro processo e espera ele ficar parado na linha 1. */
    private function start_rival(): void
    {
        $env = 'MUCRM_TEST_' . strtoupper($this->driver);

        $this->rival = proc_open([PHP_BINARY, __DIR__ . '/fixtures/deadlock_rival.php'], [1 => ['pipe', 'w'], 2 => STDERR], $pipes, null, [
            'RIVAL_DSN'    => $this->liveDsn,
            'RIVAL_USER'   => (string) getenv("{$env}_USER"),
            'RIVAL_PASS'   => (string) getenv("{$env}_PASS"),
            'RIVAL_DRIVER' => $this->driver,
        ] + getenv());

        $this->assertSame("ready\n", fgets($pipes[1]));
        usleep(400_000);
    }

    private function migrator(): migrator
    {
        return (new migrator())->set_path($this->folder);
    }

    /** customers primeiro, cities depois, e só então a chave de customers para cities. */
    private function migrations(): void
    {
        $this->folder = sys_get_temp_dir() . '/mucrm_mig_' . bin2hex(random_bytes(4));
        mkdir($this->folder);

        $files = [
            '2026_01_01_000001_create_customers_table' => ["schema::create('customers', function (blueprint \$table) { \$table->id(); \$table->foreign_id('city_id'); });", "schema::drop_if_exists('customers');"],
            '2026_01_01_000002_create_cities_table'    => ["schema::create('cities', function (blueprint \$table) { \$table->id(); \$table->string('name'); });", "schema::drop_if_exists('cities');"],
            '2026_01_01_000003_link_customers'         => ["schema::table('customers', function (blueprint \$table) { \$table->foreign('city_id')->constrained('cities'); });", "schema::table('customers', function (blueprint \$table) { \$table->drop_foreign(['city_id']); });"],
        ];

        foreach ($files as $name => [$up, $down]) {
            file_put_contents("{$this->folder}/{$name}.php", <<<PHP
<?php

use MUCRM\\engine\\database\\migrations\\migration;
use MUCRM\\engine\\schema\\blueprint;
use MUCRM\\engine\\schema\\schema;

return new class extends migration
{
    public function up(): void
    {
        {$up}
    }

    public function down(): void
    {
        {$down}
    }
};
PHP);
        }
    }
}
