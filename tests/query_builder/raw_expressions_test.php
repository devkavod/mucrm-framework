<?php

namespace MUCRM\Tests\query_builder;

use InvalidArgumentException;
use MUCRM\engine\eloquent\query\expression;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Expressões SQL brutas no Query builder e COLLATE em identificadores.
 *
 * Três coisas diferentes, que o builder não pode misturar:
 *   - identificador (tabela/coluna): sempre escapado, inclusive com COLLATE;
 *   - valor: sempre ? + binding;
 *   - SQL bruto: só quando pedido (raw(), *_raw()), entra literal.
 */
class raw_expressions_test extends query_builder_case
{
    // ─── COLLATE em identificadores ──────────────────────────────────────────

    public function test_collate_keeps_the_column_escaped_and_the_collation_outside(): void
    {
        $sql = $this->query('sqlsrv')
            ->join('Company', 'Company.TradeName', '=', 'Customer.Name COLLATE DATABASE_DEFAULT')
            ->to_sql();

        // Antes: [Customer].[NameCOLLATEDATABASE_DEFAULT]
        $this->assertSame(
            'SELECT * FROM [Customer] INNER JOIN [Company] ON [Company].[TradeName] = [Customer].[Name] COLLATE DATABASE_DEFAULT',
            $sql
        );
    }

    public function test_collate_in_select_where_order_and_group(): void
    {
        $query = $this->query('sqlsrv')
            ->select('Customer.Name COLLATE DATABASE_DEFAULT as Name', 'Credit')
            ->where('Customer.Name COLLATE Latin1_General_CS_AS', 'MariaLima')
            ->group_by('Customer.Name COLLATE DATABASE_DEFAULT', 'Credit')
            ->order_by('Name COLLATE Latin1_General_CS_AS', 'desc');

        $this->assertSame(
            'SELECT [Customer].[Name] COLLATE DATABASE_DEFAULT AS [Name], [Credit] FROM [Customer]'
            . ' WHERE [Customer].[Name] COLLATE Latin1_General_CS_AS = ?'
            . ' GROUP BY [Customer].[Name] COLLATE DATABASE_DEFAULT, [Credit]'
            . ' ORDER BY [Name] COLLATE Latin1_General_CS_AS DESC',
            $query->to_sql()
        );
        $this->assertSame(['MariaLima'], $query->get_bindings());
    }

    public function test_collate_uses_the_syntax_of_each_driver(): void
    {
        $this->assertSame(
            'SELECT * FROM `Customer` WHERE `Customer`.`Name` COLLATE utf8mb4_bin = ?',
            $this->query('mysql')->where('Customer.Name COLLATE utf8mb4_bin', 'MariaLima')->to_sql()
        );

        // PostgreSQL: a collation é um identificador e vai entre aspas.
        $this->assertSame(
            'SELECT * FROM "Customer" WHERE "Customer"."Name" COLLATE "C" = ?',
            $this->query('pgsql')->where('Customer.Name COLLATE C', 'MariaLima')->to_sql()
        );
    }

    public function test_collate_with_invalid_name_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->query('sqlsrv')->where('Name COLLATE Latin1;DROP', 'x');
    }

    public function test_column_without_collate_is_unchanged(): void
    {
        // Nome de coluna que contém "collate" não é tratado como COLLATE.
        $this->assertSame(
            'SELECT [Customer].[collate_name] FROM [Customer]',
            $this->query('sqlsrv')->select('Customer.collate_name')->to_sql()
        );
    }

    // ─── JOIN ────────────────────────────────────────────────────────────────

    #[DataProvider('drivers')]
    public function test_conventional_join_and_left_join_are_unchanged(string $driver): void
    {
        $sql = $this->query($driver)
            ->join('Company', 'Company.TradeName', '=', 'Customer.CompanyName')
            ->left_join('AccountCustomer as ac', 'ac.Id', '=', 'Customer.AccountID')
            ->to_sql();

        $this->assertSame(
            'SELECT * FROM ' . $this->q($driver, 'Customer')
            . ' INNER JOIN ' . $this->q($driver, 'Company') . ' ON ' . $this->q($driver, 'Company.TradeName') . ' = ' . $this->q($driver, 'Customer.CompanyName')
            . ' LEFT JOIN ' . $this->q($driver, 'AccountCustomer') . ' AS ' . $this->q($driver, 'ac')
            . ' ON ' . $this->q($driver, 'ac.Id') . ' = ' . $this->q($driver, 'Customer.AccountID'),
            $sql
        );
    }

    public function test_left_join_accepts_raw_on_either_side(): void
    {
        $sql = $this->query('sqlsrv')
            ->left_join('Company', new expression('UPPER([Company].[TradeName])'), '=', 'Customer.CompanyName')
            ->to_sql();

        $this->assertSame(
            'SELECT * FROM [Customer] LEFT JOIN [Company] ON UPPER([Company].[TradeName]) = [Customer].[CompanyName]',
            $sql
        );
    }

    public function test_raw_helper_works_in_join(): void
    {
        $sql = $this->query('sqlsrv')
            ->join('Company', 'Company.TradeName', '=', raw('[Customer].[CompanyName] COLLATE Latin1_General_CI_AS'))
            ->to_sql();

        $this->assertSame(
            'SELECT * FROM [Customer] INNER JOIN [Company] ON [Company].[TradeName] = [Customer].[CompanyName] COLLATE Latin1_General_CI_AS',
            $sql
        );
    }

    public function test_join_raw_escapes_the_table_and_keeps_the_on_literal(): void
    {
        $query = $this->query('sqlsrv')
            ->join_raw('CompanyMember', '[CompanyMember].[Name] = [Customer].[Name] COLLATE DATABASE_DEFAULT AND [CompanyMember].[Status] = ?', [1])
            ->left_join_raw('Company as g', '[g].[TradeName] = [CompanyMember].[TradeName]');

        $this->assertSame(
            'SELECT * FROM [Customer]'
            . ' INNER JOIN [CompanyMember] ON [CompanyMember].[Name] = [Customer].[Name] COLLATE DATABASE_DEFAULT AND [CompanyMember].[Status] = ?'
            . ' LEFT JOIN [Company] AS [g] ON [g].[TradeName] = [CompanyMember].[TradeName]',
            $query->to_sql()
        );
        $this->assertSame([1], $query->get_final_bindings());
    }

    public function test_join_raw_with_empty_on_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->query('sqlsrv')->join_raw('Company', '   ');
    }

    public function test_join_identifiers_are_still_escaped(): void
    {
        $sql = $this->query('sqlsrv')
            ->join('Company]; DROP TABLE Customer --', 'Company.TradeName', '=', 'Customer.CompanyName')
            ->join_raw('Company2"; DELETE', '1 = 1')
            ->to_sql();

        $this->assertStringContainsString('INNER JOIN [CompanyDROPTABLECustomer] ON', $sql);
        $this->assertStringContainsString('INNER JOIN [Company2DELETE] ON 1 = 1', $sql);
        $this->assertStringNotContainsString('DROP TABLE', $sql);
    }

    public function test_join_operator_is_still_whitelisted(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->query('sqlsrv')->join('Company', 'Company.TradeName', '= 1; --', 'Customer.CompanyName');
    }

    // ─── Ordem dos bindings: SELECT → JOIN → WHERE ───────────────────────────

    public function test_bindings_follow_the_sql_order(): void
    {
        $query = $this->query('sqlsrv')
            ->select_raw('? AS tag', ['x'])
            ->join_raw('CompanyMember', '[CompanyMember].[Name] = [Customer].[Name] AND [CompanyMember].[Status] = ?', [1])
            ->where('Credit', '>=', 100)
            ->where_in('Segment', [0, 16]);

        $this->assertSame(['x', 1, 100, 0, 16], $query->get_final_bindings());
        $this->assertSame([100, 0, 16], $query->get_where_bindings());
    }

    public function test_join_bindings_are_cleared_after_running(): void
    {
        $this->seed('sqlsrv');

        $query = $this->query('sqlsrv')
            ->join_raw('CompanyMember', '[CompanyMember].[Name] = [Customer].[Name] AND [CompanyMember].[Status] = ?', [1]);
        $query->get();

        $this->assertSame([], $query->get_final_bindings());
        $this->assertSame('SELECT * FROM [Customer]', $query->to_sql());
    }

    // ─── Execução (SQLite aceita [colchetes], `crases` e COLLATE NOCASE) ─────

    #[DataProvider('drivers')]
    public function test_join_with_collate_runs_and_matches_case_insensitively(string $driver): void
    {
        $this->seed($driver);

        // Sem COLLATE o SQLite compara em binário: 'mucrm' ≠ 'MUCRM'.
        $plain = $this->query($driver)
            ->select('Customer.Name')
            ->join('Company', 'Company.TradeName', '=', 'Customer.CompanyName')
            ->get()->pluck('Name');

        $collated = $this->query($driver)
            ->select('Customer.Name')
            ->join('Company', 'Company.TradeName', '=', 'Customer.CompanyName COLLATE NOCASE')
            ->order_by('Customer.Name')
            ->get()->pluck('Name');

        $this->assertSame([], array_values($plain));
        $this->assertSame(['DaviRocha', 'MariaLima'], array_values($collated));
    }

    #[DataProvider('drivers')]
    public function test_join_raw_with_bindings_runs(string $driver): void
    {
        $this->seed($driver);

        $rows = $this->query($driver)
            ->select('Customer.Name')
            ->select_raw('? AS tag', ['vip'])
            ->join_raw('CompanyMember', $this->q($driver, 'CompanyMember.Name') . ' = ' . $this->q($driver, 'Customer.Name') . ' AND ' . $this->q($driver, 'CompanyMember.Status') . ' = ?', [1])
            ->where('Customer.Credit', '>=', 100)
            ->order_by('Customer.Name')
            ->get();

        $this->assertSame(['MariaLima'], array_values($rows->pluck('Name')));
        $this->assertSame(['vip'], array_values($rows->pluck('tag')));
    }

    #[DataProvider('drivers')]
    public function test_left_join_raw_keeps_rows_without_match(string $driver): void
    {
        $this->seed($driver);

        $rows = $this->query($driver)
            ->select('Customer.Name', 'CompanyMember.Status')
            ->left_join_raw('CompanyMember', $this->q($driver, 'CompanyMember.Name') . ' = ' . $this->q($driver, 'Customer.Name') . ' AND ' . $this->q($driver, 'CompanyMember.Status') . ' = ?', [1])
            ->order_by('Customer.Name')
            ->get();

        $this->assertSame(['DaviRocha', 'LucasReis', 'MariaLima'], array_values($rows->pluck('Name')));
        $this->assertSame([null, null, 1], array_map(static fn ($v) => $v === null ? null : (int) $v, array_values($rows->pluck('Status'))));
    }

    #[DataProvider('drivers')]
    public function test_count_and_exists_send_the_join_bindings(string $driver): void
    {
        $this->seed($driver);

        $build = fn () => $this->query($driver)
            ->join_raw('CompanyMember', $this->q($driver, 'CompanyMember.Name') . ' = ' . $this->q($driver, 'Customer.Name') . ' AND ' . $this->q($driver, 'CompanyMember.Status') . ' = ?', [0])
            ->where('Customer.Credit', '>', 50)
            ->set_primary_key('Name');

        $this->assertSame(1, $build()->count());

        // exists() usa TOP 1 no SQL Server, que o SQLite não executa.
        if ($driver === 'mysql') {
            $this->assertTrue($build()->exists());
        }
    }

    public function test_first_sends_the_join_bindings(): void
    {
        $this->seed('mysql');

        $row = $this->query('mysql')
            ->select('Customer.Name')
            ->join_raw('CompanyMember', '`CompanyMember`.`Name` = `Customer`.`Name` AND `CompanyMember`.`Status` = ?', [0])
            ->first();

        $this->assertSame('DaviRocha', $row->Name);
    }

    /**
     * Customer.CompanyName em minúsculas e Company.TradeName em maiúsculas: o JOIN
     * só casa com COLLATE NOCASE.
     */
    private function seed(string $driver): void
    {
        $pdo = $this->connection($driver);

        $pdo->exec('CREATE TABLE Customer (Name TEXT PRIMARY KEY, CompanyName TEXT, Credit INTEGER)');
        $pdo->exec('CREATE TABLE Company (TradeName TEXT PRIMARY KEY)');
        $pdo->exec('CREATE TABLE CompanyMember (Name TEXT, TradeName TEXT, Status INTEGER)');

        $pdo->exec("INSERT INTO Customer VALUES ('MariaLima', 'mucrm', 400), ('DaviRocha', 'mucrm', 120), ('LucasReis', NULL, 30)");
        $pdo->exec("INSERT INTO Company VALUES ('MUCRM')");
        $pdo->exec("INSERT INTO CompanyMember VALUES ('MariaLima', 'MUCRM', 1), ('DaviRocha', 'MUCRM', 0)");
    }
}
