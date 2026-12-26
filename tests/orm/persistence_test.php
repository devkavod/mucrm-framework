<?php

namespace MUCRM\Tests\orm;

use MUCRM\engine\database\connection;
use MUCRM\engine\eloquent\concerns\has_uuids;
use MUCRM\engine\eloquent\model;
use MUCRM\Tests\support\any_database;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** find()/refresh() sem cache, id do INSERT, chave natural, e first_or_create em disputa. */
class persistence_test extends TestCase
{
    use any_database;

    private function customers(string $driver): void
    {
        $this->open($driver, 'persist');
        $this->make_table('ps_customers', ['name VARCHAR(50)', 'document VARCHAR(20) UNIQUE', 'balance DECIMAL(12, 2) NOT NULL DEFAULT 0']);
    }

    #[DataProvider('databases')]
    public function test_find_and_refresh_always_read_the_database(string $driver): void
    {
        $this->customers($driver);
        $ana = ps_customer::create(['name' => 'Ana', 'document' => '1']);

        $this->pdo->exec("UPDATE ps_customers SET name = 'Outra' WHERE id = {$ana->id}");
        $this->assertSame('Outra', ps_customer::find($ana->id)->name);
        $this->assertSame('Outra', $ana->refresh()->name);

        // Uma linha desfeita não pode aparecer no find().
        $id = null;

        try {
            connection::get_instance()->transaction(function () use (&$id): void {
                $id = ps_customer::create(['name' => 'Fantasma', 'document' => '2'])->id;
                ps_customer::find($id);

                throw new \RuntimeException('desfaz');
            });
        } catch (\RuntimeException) {
        }

        $this->assertNotNull($id);
        $this->assertNull(ps_customer::find($id));
        model::flush_model_cache();
    }

    #[DataProvider('databases')]
    public function test_insert_id_with_a_trigger_that_writes_another_table(string $driver): void
    {
        $this->customers($driver);
        $this->make_table('ps_log', ['customer VARCHAR(50)']);
        $this->pdo->exec("INSERT INTO ps_log (customer) VALUES ('a'), ('b'), ('c'), ('d')");

        foreach (match (true) {
            $this->is_sql_server()     => ['CREATE TRIGGER ps_tr ON ps_customers AFTER INSERT AS INSERT INTO ps_log (customer) SELECT name FROM inserted'],
            $this->driver === 'pgsql' => [
                "CREATE FUNCTION ps_fn() RETURNS trigger AS 'BEGIN INSERT INTO ps_log (customer) VALUES (NEW.name); RETURN NEW; END' LANGUAGE plpgsql",
                'CREATE TRIGGER ps_tr AFTER INSERT ON ps_customers FOR EACH ROW EXECUTE FUNCTION ps_fn()',
            ],
            $this->driver === 'fake'  => [],
            default                   => ['CREATE TRIGGER ps_tr AFTER INSERT ON ps_customers FOR EACH ROW INSERT INTO ps_log (customer) VALUES (NEW.name)'],
        } as $sql) {
            $this->pdo->exec($sql);
        }

        $ana = ps_customer::create(['name' => 'Ana', 'document' => '1']);
        $this->assertSame(1, (int) $ana->id);
        $this->assertSame('Ana', ps_customer::find($ana->id)->name);

        $bia = connection::get_instance()->table('ps_customers')->first_or_create(['document' => '2'], ['name' => 'Bia']);
        $this->assertSame([2, 'Bia'], [(int) $bia->id, $bia->name]);
    }

    #[DataProvider('databases')]
    public function test_natural_uuid_and_ulid_keys(string $driver): void
    {
        $this->open($driver, 'persist');
        $this->make_table('ps_states', ['code VARCHAR(2) PRIMARY KEY', 'name VARCHAR(50)'], false);
        $this->make_table('ps_files', ['id VARCHAR(36) PRIMARY KEY', 'name VARCHAR(50)'], false);

        // Antes, no PostgreSQL: "lastval is not yet defined in this session".
        $state = new ps_state();
        $state->force_fill(['code' => 'PE', 'name' => 'Pernambuco'])->save();
        $this->assertSame('PE', $state->code);
        $this->assertSame('Pernambuco', ps_state::find('PE')->name);

        // Uma chave sem auto-incremento informada num model que não declarou isso.
        $plain = new ps_plain_state();
        $plain->force_fill(['code' => 'BA', 'name' => 'Bahia'])->save();
        $this->assertSame('BA', $plain->code);

        $uuid = ps_uuid_file::create(['name' => 'a.pdf']);
        $this->assertSame(36, strlen($uuid->id));
        $this->assertSame('a.pdf', ps_uuid_file::find($uuid->id)->name);

        // ULID gerado pela aplicação.
        $ulid = '01J9ZC3Q4M8V2N7K5T6R1W0XYB';
        (new ps_file())->force_fill(['id' => $ulid, 'name' => 'b.pdf'])->save();
        $this->assertSame('b.pdf', ps_file::find($ulid)->name);
    }

    /**
     * Outra conexão cria a mesma linha entre a busca e o INSERT, com a nossa transação já aberta.
     */
    #[DataProvider('real_databases')]
    public function test_first_or_create_and_update_or_create_when_another_request_wins(string $driver): void
    {
        $this->customers($driver);
        $db    = connection::get_instance();
        $other = $this->live_second_pdo();
        // O MariaDB 11.6+ recusa a leitura de uma linha mais nova que a transação (erro 1020):
        // ali quem repete é o DB::transaction(..., attempts: 2).
        $mariadb = $driver === 'mysql' && str_contains($this->value('SELECT VERSION()'), 'MariaDB');

        foreach (['first' => '10', 'update' => '20'] as $method => $document) {
            // Dispara uma vez, depois da busca e antes do INSERT.
            ps_racing_customer::$before = static function () use ($other, $document): void {
                $other->exec("INSERT INTO ps_customers (name, document) VALUES ('Do outro', '{$document}')");
            };

            $found = $db->transaction(function () use ($method, $document, $db) {
                // MySQL: fixa a foto da transação antes da linha do outro.
                $db->select('SELECT COUNT(*) AS n FROM ps_customers');

                $row = $method === 'first'
                    ? ps_racing_customer::first_or_create(['document' => $document], ['name' => 'Meu'])
                    : ps_racing_customer::update_or_create(['document' => $document], ['name' => 'Meu']);

                // A transação do chamador continua valendo.
                $db->table('ps_customers')->insert(['name' => 'Depois', 'document' => "9{$document}"]);

                return $row;
            }, $mariadb ? 2 : 1);

            $this->assertSame($method === 'first' ? 'Do outro' : 'Meu', $found->name);
            $this->assertSame($method === 'first' ? 'Do outro' : 'Meu', $this->value("SELECT name FROM ps_customers WHERE document = '{$document}'"));
            $this->assertSame('1', $this->value("SELECT COUNT(*) FROM ps_customers WHERE document = '9{$document}'"));
        }
    }

    #[DataProvider('databases')]
    public function test_update_or_create_applies_the_values_to_the_row_of_another_request(string $driver): void
    {
        $this->customers($driver);

        ps_racing_customer::$before = function (): void {
            $this->pdo->exec("INSERT INTO ps_customers (name, document) VALUES ('Do outro', '30')");
        };

        // Antes: devolvia a linha do outro sem gravar os valores.
        $this->assertSame('Meu', ps_racing_customer::update_or_create(['document' => '30'], ['name' => 'Meu'])->name);
        $this->assertSame('Meu', $this->value("SELECT name FROM ps_customers WHERE document = '30'"));
    }

    #[DataProvider('databases')]
    public function test_date_casts_do_not_look_changed(string $driver): void
    {
        $this->open($driver, 'persist');
        $this->make_table('ps_events', ['name VARCHAR(50)', 'starts_at VARCHAR(30)', 'created_at VARCHAR(30) NULL', 'updated_at VARCHAR(30) NULL']);

        $event = ps_event::create(['name' => 'Reunião', 'starts_at' => '2026-12-26 10:00:00']);
        $this->assertInstanceOf(\DateTimeInterface::class, $event->created_at);

        $loaded            = ps_event::find($event->id);
        $loaded->starts_at = '2026-12-26 10:00:00';
        $this->assertFalse($loaded->is_dirty());
        $loaded->starts_at = '2026-12-26 11:00:00';
        $this->assertTrue($loaded->is_dirty());
    }
}

class ps_customer extends model
{
    protected string $table = 'ps_customers';
    protected bool $timestamps = false;
    protected $fillable = ['name', 'document', 'balance'];
}

class ps_racing_customer extends ps_customer
{
    public static ?\Closure $before = null;

    protected static function booted(): void
    {
        static::creating(static function (): void {
            $before       = self::$before;
            self::$before = null;

            if ($before !== null) {
                $before();
            }
        });
    }
}

class ps_state extends model
{
    protected string $table = 'ps_states';
    protected string $primaryKey = 'code';

    public function get_incrementing(): bool
    {
        return false;
    }

    protected bool $timestamps = false;
}

class ps_plain_state extends model
{
    protected string $table = 'ps_states';
    protected string $primaryKey = 'code';
    protected bool $timestamps = false;
}

class ps_uuid_file extends model
{
    use has_uuids;

    protected string $table = 'ps_files';
    protected bool $timestamps = false;
    protected $fillable = ['name'];
}

class ps_file extends model
{
    protected string $table = 'ps_files';
    protected bool $timestamps = false;
}

class ps_event extends model
{
    protected string $table = 'ps_events';
    protected $fillable = ['name', 'starts_at'];
    protected $casts = ['starts_at' => 'datetime', 'created_at' => 'datetime', 'updated_at' => 'datetime'];
}
