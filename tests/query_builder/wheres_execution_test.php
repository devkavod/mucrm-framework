<?php

namespace MUCRM\Tests\query_builder;

use MUCRM\engine\eloquent\builder;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Executa as condições de verdade (SQLite em memória) com as gramáticas
 * MySQL e SQL Server. Valida resultados e, principalmente, a ORDEM dos bindings
 * em get(), count(), update() e destroy().
 *
 * Funções exclusivas de cada banco (DATEPART, CAST AS DATE, collations) são
 * cobertas em wheres_compile_test e wheres_live_database_test.
 */
class wheres_execution_test extends query_builder_case
{
    private function seed(string $driver): PDO
    {
        $pdo = $this->connection($driver);

        $pdo->exec('CREATE TABLE IF NOT EXISTS Customer (id INTEGER PRIMARY KEY, Name TEXT, AccountID TEXT, Credit INTEGER, Segment INTEGER, Flags INTEGER, Company TEXT NULL, created_at TEXT)');
        $pdo->exec('CREATE TABLE IF NOT EXISTS CompanyMember (Name TEXT, TradeName TEXT, Status INTEGER)');
        $pdo->exec('DELETE FROM Customer');
        $pdo->exec('DELETE FROM CompanyMember');

        $rows = [
            [1, 'MariaLima', 'acc1', 400, 0, 0, 'MUCRM', '2025-01-10 10:00:00'],
            [2, 'LucasReis', 'acc2', 350, 16, 0, null, '2025-02-15 08:30:00'],
            [3, 'DaviRocha', 'acc3', 120, 64, 0, 'MUCRM', '2025-02-15 23:59:00'],
            [4, 'GabiDias', 'admin', 400, 0, 32, null, '2024-12-31 12:00:00'],
            [5, 'ElisaPrado', 'acc5', 200, 32, 0, 'Arena', '2025-03-01 00:00:00'],
        ];

        $insert = $pdo->prepare('INSERT INTO Customer VALUES (?, ?, ?, ?, ?, ?, ?, ?)');

        foreach ($rows as $row) {
            $insert->execute($row);
        }

        $member = $pdo->prepare('INSERT INTO CompanyMember VALUES (?, ?, ?)');

        foreach ([['MariaLima', 'MUCRM', 128], ['DaviRocha', 'MUCRM', 0], ['ElisaPrado', 'Arena', 128]] as $row) {
            $member->execute($row);
        }

        return $pdo;
    }

    private function names(builder $query): array
    {
        $names = $query->select('Name')->order_by('id')->get()->pluck('Name');

        return array_values($names);
    }

    #[DataProvider('drivers')]
    public function test_basic_or_and_nested(string $driver): void
    {
        $this->seed($driver);

        $this->assertSame(['MariaLima', 'GabiDias'], $this->names($this->query($driver)->where('Credit', 400)));
        $this->assertSame(['MariaLima', 'LucasReis'], $this->names($this->query($driver)->where('Name', 'MariaLima')->or_where('Name', 'LucasReis')));
        $this->assertSame(
            ['MariaLima', 'LucasReis'],
            $this->names($this->query($driver)->where('Flags', 0)->where(function (builder $q) {
                $q->where('Segment', 16)->or_where('Credit', '>=', 400);
            }))
        );
    }

    #[DataProvider('drivers')]
    public function test_in_null_between_column(string $driver): void
    {
        $this->seed($driver);

        $this->assertSame(['MariaLima', 'GabiDias', 'ElisaPrado'], $this->names($this->query($driver)->where_in('Segment', [0, 32])));
        $this->assertSame(['LucasReis', 'DaviRocha'], $this->names($this->query($driver)->where_not_in('Segment', [0, 32])));
        $this->assertSame([], $this->names($this->query($driver)->where_in('Segment', [])));
        $this->assertCount(5, $this->names($this->query($driver)->where_not_in('Segment', [])));
        $this->assertSame(['LucasReis', 'GabiDias'], $this->names($this->query($driver)->where_null('Company')));
        $this->assertSame(['MariaLima', 'LucasReis', 'ElisaPrado'], $this->names($this->query($driver)->where_between('Credit', [200, 350])->or_where('Name', 'MariaLima')));
        $this->assertSame(['DaviRocha', 'GabiDias'], $this->names($this->query($driver)->where_not_between('Credit', [200, 350])->where('Credit', '!=', 400)->or_where('Flags', 32)));
        $this->assertSame(['GabiDias'], $this->names($this->query($driver)->where_column('Segment', '<', 'Flags')));
    }

    #[DataProvider('drivers')]
    public function test_exists_and_sub_with_bindings(string $driver): void
    {
        $this->seed($driver);

        $active = function (builder $q) {
            $q->table('CompanyMember')->where_column('CompanyMember.Name', 'Customer.Name')->where('Status', 128);
        };

        $this->assertSame(
            ['MariaLima'],
            $this->names($this->query($driver)->where('Credit', '>', 300)->where_exists($active)->where('Flags', 0))
        );
        $this->assertSame(
            ['LucasReis', 'GabiDias'],
            $this->names($this->query($driver)->where_not_exists(fn (builder $q) => $q->table('CompanyMember')->where_column('CompanyMember.Name', 'Customer.Name')))
        );
        $this->assertSame(
            ['MariaLima', 'LucasReis', 'GabiDias'],
            $this->names($this->query($driver)->where_sub('Credit', '>', function (builder $q) {
                $q->table('Customer')->select_raw('AVG(Credit) + ?', [10])->where('Flags', 0);
            }))
        );
        $this->assertSame(
            ['MariaLima', 'DaviRocha'],
            $this->names($this->query($driver)->where_sub('Name', 'IN', $this->query($driver, 'CompanyMember')->select('Name')->where('TradeName', 'MUCRM')))
        );

        $this->assertSame(1, $this->query($driver)->where('Credit', '>', 300)->where_exists($active)->where('Flags', 0)->count());
    }

    #[DataProvider('drivers')]
    public function test_like_any_all_none(string $driver): void
    {
        $this->seed($driver);

        $this->assertSame(['MariaLima'], $this->names($this->query($driver)->where_like('Name', 'Maria%')));
        $this->assertSame(['LucasReis', 'GabiDias', 'ElisaPrado'], $this->names($this->query($driver)->where_not_like('Company', 'MUC%')->or_where_null('Company')));
        $this->assertSame(['GabiDias'], $this->names($this->query($driver)->where_any(['Name', 'AccountID'], 'LIKE', '%admin%')->or_where_any(['Name'], 'GabiDias')));
        $this->assertSame(['MariaLima', 'GabiDias'], $this->names($this->query($driver)->where_all(['Credit'], '>=', 400)));
        $this->assertSame(['LucasReis', 'DaviRocha', 'ElisaPrado'], $this->names($this->query($driver)->where_none(['Name', 'AccountID'], 'LIKE', '%a%x%')->where_none(['Segment'], 0)));
    }

    #[DataProvider('drivers')]
    public function test_update_and_destroy_respect_binding_order(string $driver): void
    {
        $pdo = $this->seed($driver);

        $updated = $this->query($driver)
            ->where('Flags', 0)
            ->where_exists(fn (builder $q) => $q->table('CompanyMember')->where_column('CompanyMember.Name', 'Customer.Name')->where('TradeName', 'MUCRM'))
            ->where('Credit', '<', 200)
            ->update(['Credit' => 201]);

        $this->assertTrue($updated);
        $this->assertSame('201', (string) $pdo->query("SELECT Credit FROM Customer WHERE Name = 'DaviRocha'")->fetchColumn());
        $this->assertSame('400', (string) $pdo->query("SELECT Credit FROM Customer WHERE Name = 'MariaLima'")->fetchColumn());

        $this->query($driver)
            ->where_not_exists(fn (builder $q) => $q->table('CompanyMember')->where_column('CompanyMember.Name', 'Customer.Name'))
            ->where('Flags', 32)
            ->destroy();

        $this->assertSame(['MariaLima', 'LucasReis', 'DaviRocha', 'ElisaPrado'], $this->names($this->query($driver)));
    }

    #[DataProvider('drivers')]
    public function test_null_variable_does_not_match_null_rows(string $driver): void
    {
        $this->seed($driver);

        // Uma variável nula por engano não pode "casar" linhas com a coluna NULL.
        $company = null;

        $this->assertSame([], $this->names($this->query($driver)->where('Company', $company)));
        $this->assertSame(['LucasReis', 'GabiDias'], $this->names($this->query($driver)->where_null('Company')));
    }

    public function test_where_date_executes_with_mysql_grammar(): void
    {
        $this->seed('mysql');

        // DATE() existe no MySQL e no SQLite: valida a comparação pelo dia ignorando a hora.
        $this->assertSame(['LucasReis', 'DaviRocha'], $this->names($this->query('mysql')->where_date('created_at', '2025-02-15')));
        $this->assertSame(['MariaLima', 'GabiDias'], $this->names($this->query('mysql')->where_date('created_at', '<', '2025-02-01')));
    }

    public function test_exists_check_with_bindings(): void
    {
        // exists() usa LIMIT 1 (MySQL); no SQL Server vira TOP 1, que o SQLite não executa.
        $this->seed('mysql');

        $this->assertTrue($this->query('mysql')->where_any(['Name', 'AccountID'], 'admin')->exists());
        $this->assertFalse($this->query('mysql')->where_in('Segment', [99])->exists());
    }
}
