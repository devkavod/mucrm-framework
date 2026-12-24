<?php

namespace MUCRM\Tests\query_builder;

use MUCRM\engine\eloquent\builder;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Testes contra bancos REAIS (opcionais).
 *
 * Executam somente quando as variáveis de ambiente estão definidas:
 *
 *   MUCRM_TEST_MYSQL_DSN="mysql:host=127.0.0.1;dbname=teste"   MUCRM_TEST_MYSQL_USER   MUCRM_TEST_MYSQL_PASS
 *   MUCRM_TEST_SQLSRV_DSN="sqlsrv:Server=localhost;Database=teste;TrustServerCertificate=1"
 *                                                               MUCRM_TEST_SQLSRV_USER  MUCRM_TEST_SQLSRV_PASS
 *   MUCRM_TEST_PGSQL_DSN="pgsql:host=127.0.0.1;dbname=teste"     MUCRM_TEST_PGSQL_USER   MUCRM_TEST_PGSQL_PASS
 *
 * Nenhum dado existente é alterado:
 *   - MySQL: um banco mucrm_t_wh_* só do teste, apagado no final (tabela TEMPORARY
 *     não serve: o MySQL não deixa a mesma aparecer duas vezes numa consulta);
 *   - SQL Server e PostgreSQL: tabelas criadas dentro de uma transação que sofre ROLLBACK.
 */
class wheres_live_database_test extends TestCase
{
    private ?PDO $pdo = null;

    private string $driver = '';

    /** Banco de rascunho do MySQL (apagado no tearDown). */
    private string $database = '';

    public static function live_drivers(): array
    {
        return ['mysql' => ['mysql'], 'sqlsrv' => ['sqlsrv'], 'pgsql' => ['pgsql']];
    }

    private function connect(string $driver): PDO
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
        $this->pdo    = new PDO($dsn, getenv("{$prefix}_USER") ?: null, getenv("{$prefix}_PASS") ?: null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);

        if ($driver === 'sqlsrv') {
            $this->pdo->beginTransaction();
            $this->pdo->exec('CREATE TABLE mucrm_t_contact (id INT PRIMARY KEY, Name VARCHAR(20), Credit INT, Company VARCHAR(20) NULL, created_at DATETIME)');
            $this->pdo->exec('CREATE TABLE mucrm_t_member (Name VARCHAR(20), TradeName VARCHAR(20))');
        } elseif ($driver === 'pgsql') {
            // Aspas: o framework cita os nomes, e sem elas o PostgreSQL guardaria em minúsculas.
            $this->pdo->beginTransaction();
            $this->pdo->exec('CREATE TABLE mucrm_t_contact (id INT PRIMARY KEY, "Name" VARCHAR(20), "Credit" INT, "Company" VARCHAR(20) NULL, created_at TIMESTAMP)');
            $this->pdo->exec('CREATE TABLE mucrm_t_member ("Name" VARCHAR(20), "TradeName" VARCHAR(20))');
        } else {
            $this->database = 'mucrm_t_wh_' . bin2hex(random_bytes(4));
            $this->pdo->exec("CREATE DATABASE `{$this->database}`");
            $this->pdo->exec("USE `{$this->database}`");
            $this->pdo->exec('CREATE TABLE mucrm_t_contact (id INT PRIMARY KEY, Name VARCHAR(20), Credit INT, Company VARCHAR(20) NULL, created_at DATETIME)');
            $this->pdo->exec('CREATE TABLE mucrm_t_member (Name VARCHAR(20), TradeName VARCHAR(20))');
        }

        $this->pdo->exec("INSERT INTO mucrm_t_contact VALUES
            (1, 'MariaLima', 400, 'MUCRM', '2025-01-10 10:00:00'),
            (2, 'LucasReis', 350, NULL, '2025-02-15 08:30:00'),
            (3, 'DaviRocha', 120, 'MUCRM', '2025-02-15 23:59:00'),
            (4, 'marialima', 10, NULL, '2024-12-31 12:00:00')");
        $this->pdo->exec("INSERT INTO mucrm_t_member VALUES ('MariaLima', 'MUCRM'), ('DaviRocha', 'MUCRM')");

        return $this->pdo;
    }

    protected function tearDown(): void
    {
        if ($this->pdo && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }

        if ($this->pdo && $this->database !== '') {
            $this->pdo->exec("DROP DATABASE IF EXISTS `{$this->database}`");
        }

        $this->pdo      = null;
        $this->database = '';
    }

    private function names(builder $query): array
    {
        return array_values($query->select('Name')->order_by('id')->get()->pluck('Name'));
    }

    private function table(string $name = 'mucrm_t_contact'): builder
    {
        return new builder($this->pdo, $name);
    }

    #[DataProvider('live_drivers')]
    public function test_dates_on_real_database(string $driver): void
    {
        $this->connect($driver);

        $this->assertSame(['LucasReis', 'DaviRocha'], $this->names($this->table()->where_date('created_at', '2025-02-15')));
        $this->assertSame(['LucasReis', 'DaviRocha'], $this->names($this->table()->where_month('created_at', 2)->where_year('created_at', 2025)));
        $this->assertSame(['MariaLima'], $this->names($this->table()->where_day('created_at', 10)));
        $this->assertSame(['marialima'], $this->names($this->table()->where_year('created_at', '<', 2025)));
    }

    #[DataProvider('live_drivers')]
    public function test_like_and_case_sensitivity_on_real_database(string $driver): void
    {
        $this->connect($driver);

        // Padrão: collation da coluna (normalmente não diferencia maiúsculas).
        $this->assertCount(2, $this->names($this->table()->where_like('Name', 'marialima')));
        $this->assertSame(['MariaLima'], $this->names($this->table()->where_like('Name', 'Maria%', 'AND', false, true)));
        $this->assertSame(['LucasReis', 'DaviRocha', 'marialima'], $this->names($this->table()->where_not_like('Name', 'Maria%', 'AND', true)));
    }

    #[DataProvider('live_drivers')]
    public function test_exists_sub_and_pagination_on_real_database(string $driver): void
    {
        $this->connect($driver);

        $this->assertSame(
            ['MariaLima'],
            $this->names($this->table()->where('Credit', '>', 300)->where_exists(function (builder $q) {
                $q->table('mucrm_t_member')->where_column('mucrm_t_member.Name', 'mucrm_t_contact.Name')->where('TradeName', 'MUCRM');
            }))
        );
        $this->assertSame(
            ['MariaLima', 'LucasReis'],
            $this->names($this->table()->where_sub('Credit', '>', fn (builder $q) => $q->table('mucrm_t_contact')->select_raw($this->driver === 'pgsql' ? 'AVG("Credit")' : 'AVG(Credit)')))
        );
        $this->assertSame(['LucasReis', 'marialima'], $this->names($this->table()->where_null('Company')));
        $this->assertSame([], $this->names($this->table()->where('Company', null)));

        $page = $this->table()->select('Name')->where_not_null('created_at')->order_by('id')->limit(2)->offset(1)->get()->pluck('Name');
        $this->assertSame(['LucasReis', 'DaviRocha'], array_values($page));
    }
}
