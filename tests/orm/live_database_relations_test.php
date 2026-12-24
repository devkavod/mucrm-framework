<?php

namespace MUCRM\Tests\orm;

use MUCRM\engine\eloquent\container;
use MUCRM\engine\eloquent\model;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Conta com chave CHAR (como accounts.account_code). */
class live_account extends model
{
    protected string $table = 'mucrm_t_account';
    protected string $primaryKey = 'account_code';
    protected bool $timestamps = false;

    public function contacts()
    {
        return $this->has_many(live_contact::class, 'AccountID', 'account_code');
    }
}

class live_contact extends model
{
    protected string $table = 'mucrm_t_contact';
    protected string $primaryKey = 'Name';
    protected bool $timestamps = false;

    public function account()
    {
        return $this->belongs_to(live_account::class, 'AccountID', 'account_code');
    }
}

/**
 * Relacionamentos contra MySQL / PostgreSQL / SQL Server REAIS (opcional).
 *
 * Usa as mesmas variáveis de wheres_live_database_test:
 *   MUCRM_TEST_MYSQL_DSN / _USER / _PASS
 *   MUCRM_TEST_PGSQL_DSN / _USER / _PASS
 *   MUCRM_TEST_SQLSRV_DSN / _USER / _PASS
 *
 * Valida que o eager loading e o with_count casam pai ↔ filho exatamente como o
 * banco compara (collation do banco e CHAR com espaços à direita), igual ao lazy.
 * Nada é persistido: MySQL e PostgreSQL usam TEMPORARY TABLE; SQL Server, transação
 * com ROLLBACK.
 */
class live_database_relations_test extends TestCase
{
    private ?PDO $pdo = null;

    private string $driver = '';

    public static function live_drivers(): array
    {
        return ['mysql' => ['mysql'], 'pgsql' => ['pgsql'], 'sqlsrv' => ['sqlsrv']];
    }

    private function connect(string $driver): void
    {
        $prefix = 'MUCRM_TEST_' . strtoupper($driver);
        $dsn    = getenv("{$prefix}_DSN");

        if (!$dsn) {
            $this->markTestSkipped("Defina {$prefix}_DSN para testar os relacionamentos contra um {$driver} real.");
        }

        if (!in_array($driver, PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped("A extensão pdo_{$driver} não está carregada.");
        }

        $this->driver = $driver;
        $this->pdo    = new PDO($dsn, getenv("{$prefix}_USER") ?: null, getenv("{$prefix}_PASS") ?: null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);

        container::set('db', $this->pdo);

        $temporary = $driver === 'sqlsrv' ? '' : 'TEMPORARY ';

        if ($driver === 'sqlsrv') {
            $this->pdo->beginTransaction();
        }

        // PostgreSQL guarda nome sem aspas em minúsculas; com aspas, Name continua Name.
        $q = static fn (string $column): string => $driver === 'pgsql' ? "\"{$column}\"" : $column;

        $this->pdo->exec("CREATE {$temporary}TABLE mucrm_t_account (account_code CHAR(10) PRIMARY KEY, account_name VARCHAR(20))");
        $this->pdo->exec("CREATE {$temporary}TABLE mucrm_t_contact ({$q('Name')} VARCHAR(10) PRIMARY KEY, {$q('AccountID')} CHAR(10), {$q('Credit')} INT)");
        $this->pdo->exec("INSERT INTO mucrm_t_account VALUES ('admin', 'Admin'), ('partner', 'Partner'), ('guest', 'Guest')");
        $this->pdo->exec("INSERT INTO mucrm_t_contact VALUES ('MariaLima', 'ADMIN', 400), ('Elisa', 'admin', 300), ('Karina', 'partner', 200)");
    }

    protected function tearDown(): void
    {
        if ($this->pdo && $this->driver === 'sqlsrv' && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }

        $this->pdo = null;
        model::strict_mode(false);
    }

    private function key(mixed $value): string
    {
        return strtolower(rtrim((string) $value));
    }

    #[DataProvider('live_drivers')]
    public function test_eager_and_count_match_lazy_on_real_database(string $driver): void
    {
        $this->connect($driver);

        $eager = live_account::query()->with('contacts')->with_count('contacts')->order_by('account_code')->get()->get_items();

        foreach ($eager as $account) {
            $lazy = live_account::query()->where('account_code', $account->account_code)->first();

            $lazyNames  = array_map(fn ($c) => $c->Name, $lazy->contacts->get_items());
            $eagerNames = array_map(fn ($c) => $c->Name, $account->contacts->get_items());

            sort($lazyNames);
            sort($eagerNames);

            $this->assertSame($lazyNames, $eagerNames, 'Conta ' . $this->key($account->account_name));
            $this->assertSame(count($lazyNames), (int) $account->contacts_count);
        }
    }

    #[DataProvider('live_drivers')]
    public function test_belongs_to_eager_matches_lazy_on_real_database(string $driver): void
    {
        $this->connect($driver);

        $contacts = live_contact::query()->with('account')->order_by('Name')->get()->get_items();

        foreach ($contacts as $char) {
            $lazy = live_contact::query()->where('Name', $char->Name)->first();

            $this->assertSame($this->key($lazy->account?->account_code), $this->key($char->account?->account_code), $char->Name);
        }
    }

    #[DataProvider('live_drivers')]
    public function test_lazy_loading_on_single_model_in_debug(string $driver): void
    {
        $this->connect($driver);
        model::strict_mode(true);

        $account = live_account::query()->where('account_code', 'partner')->first();

        $this->assertCount(1, $account->contacts);
    }
}
