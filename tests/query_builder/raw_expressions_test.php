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
            ->join('Guild', 'Guild.G_Name', '=', 'Character.Name COLLATE DATABASE_DEFAULT')
            ->to_sql();

        // Antes: [Character].[NameCOLLATEDATABASE_DEFAULT]
        $this->assertSame(
            'SELECT * FROM [Character] INNER JOIN [Guild] ON [Guild].[G_Name] = [Character].[Name] COLLATE DATABASE_DEFAULT',
            $sql
        );
    }

    public function test_collate_in_select_where_order_and_group(): void
    {
        $query = $this->query('sqlsrv')
            ->select('Character.Name COLLATE DATABASE_DEFAULT as Name', 'cLevel')
            ->where('Character.Name COLLATE Latin1_General_CS_AS', 'MagoX')
            ->group_by('Character.Name COLLATE DATABASE_DEFAULT', 'cLevel')
            ->order_by('Name COLLATE Latin1_General_CS_AS', 'desc');

        $this->assertSame(
            'SELECT [Character].[Name] COLLATE DATABASE_DEFAULT AS [Name], [cLevel] FROM [Character]'
            . ' WHERE [Character].[Name] COLLATE Latin1_General_CS_AS = ?'
            . ' GROUP BY [Character].[Name] COLLATE DATABASE_DEFAULT, [cLevel]'
            . ' ORDER BY [Name] COLLATE Latin1_General_CS_AS DESC',
            $query->to_sql()
        );
        $this->assertSame(['MagoX'], $query->get_bindings());
    }

    public function test_collate_uses_the_syntax_of_each_driver(): void
    {
        $this->assertSame(
            'SELECT * FROM `Character` WHERE `Character`.`Name` COLLATE utf8mb4_bin = ?',
            $this->query('mysql')->where('Character.Name COLLATE utf8mb4_bin', 'MagoX')->to_sql()
        );

        // PostgreSQL: a collation é um identificador e vai entre aspas.
        $this->assertSame(
            'SELECT * FROM "Character" WHERE "Character"."Name" COLLATE "C" = ?',
            $this->query('pgsql')->where('Character.Name COLLATE C', 'MagoX')->to_sql()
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
            'SELECT [Character].[collate_name] FROM [Character]',
            $this->query('sqlsrv')->select('Character.collate_name')->to_sql()
        );
    }

    // ─── JOIN ────────────────────────────────────────────────────────────────

    #[DataProvider('drivers')]
    public function test_conventional_join_and_left_join_are_unchanged(string $driver): void
    {
        $sql = $this->query($driver)
            ->join('Guild', 'Guild.G_Name', '=', 'Character.GuildName')
            ->left_join('AccountCharacter as ac', 'ac.Id', '=', 'Character.AccountID')
            ->to_sql();

        $this->assertSame(
            'SELECT * FROM ' . $this->q($driver, 'Character')
            . ' INNER JOIN ' . $this->q($driver, 'Guild') . ' ON ' . $this->q($driver, 'Guild.G_Name') . ' = ' . $this->q($driver, 'Character.GuildName')
            . ' LEFT JOIN ' . $this->q($driver, 'AccountCharacter') . ' AS ' . $this->q($driver, 'ac')
            . ' ON ' . $this->q($driver, 'ac.Id') . ' = ' . $this->q($driver, 'Character.AccountID'),
            $sql
        );
    }

    public function test_left_join_accepts_raw_on_either_side(): void
    {
        $sql = $this->query('sqlsrv')
            ->left_join('Guild', new expression('UPPER([Guild].[G_Name])'), '=', 'Character.GuildName')
            ->to_sql();

        $this->assertSame(
            'SELECT * FROM [Character] LEFT JOIN [Guild] ON UPPER([Guild].[G_Name]) = [Character].[GuildName]',
            $sql
        );
    }

    public function test_raw_helper_works_in_join(): void
    {
        $sql = $this->query('sqlsrv')
            ->join('Guild', 'Guild.G_Name', '=', raw('[Character].[GuildName] COLLATE Latin1_General_CI_AS'))
            ->to_sql();

        $this->assertSame(
            'SELECT * FROM [Character] INNER JOIN [Guild] ON [Guild].[G_Name] = [Character].[GuildName] COLLATE Latin1_General_CI_AS',
            $sql
        );
    }

    public function test_join_raw_escapes_the_table_and_keeps_the_on_literal(): void
    {
        $query = $this->query('sqlsrv')
            ->join_raw('GuildMember', '[GuildMember].[Name] = [Character].[Name] COLLATE DATABASE_DEFAULT AND [GuildMember].[G_Status] = ?', [1])
            ->left_join_raw('Guild as g', '[g].[G_Name] = [GuildMember].[G_Name]');

        $this->assertSame(
            'SELECT * FROM [Character]'
            . ' INNER JOIN [GuildMember] ON [GuildMember].[Name] = [Character].[Name] COLLATE DATABASE_DEFAULT AND [GuildMember].[G_Status] = ?'
            . ' LEFT JOIN [Guild] AS [g] ON [g].[G_Name] = [GuildMember].[G_Name]',
            $query->to_sql()
        );
        $this->assertSame([1], $query->get_final_bindings());
    }

    public function test_join_raw_with_empty_on_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->query('sqlsrv')->join_raw('Guild', '   ');
    }

    public function test_join_identifiers_are_still_escaped(): void
    {
        $sql = $this->query('sqlsrv')
            ->join('Guild]; DROP TABLE Character --', 'Guild.G_Name', '=', 'Character.GuildName')
            ->join_raw('Guild2"; DELETE', '1 = 1')
            ->to_sql();

        $this->assertStringContainsString('INNER JOIN [GuildDROPTABLECharacter] ON', $sql);
        $this->assertStringContainsString('INNER JOIN [Guild2DELETE] ON 1 = 1', $sql);
        $this->assertStringNotContainsString('DROP TABLE', $sql);
    }

    public function test_join_operator_is_still_whitelisted(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->query('sqlsrv')->join('Guild', 'Guild.G_Name', '= 1; --', 'Character.GuildName');
    }

    // ─── Ordem dos bindings: SELECT → JOIN → WHERE ───────────────────────────

    public function test_bindings_follow_the_sql_order(): void
    {
        $query = $this->query('sqlsrv')
            ->select_raw('? AS tag', ['x'])
            ->join_raw('GuildMember', '[GuildMember].[Name] = [Character].[Name] AND [GuildMember].[G_Status] = ?', [1])
            ->where('cLevel', '>=', 100)
            ->where_in('Class', [0, 16]);

        $this->assertSame(['x', 1, 100, 0, 16], $query->get_final_bindings());
        $this->assertSame([100, 0, 16], $query->get_where_bindings());
    }

    public function test_join_bindings_are_cleared_after_running(): void
    {
        $this->seed('sqlsrv');

        $query = $this->query('sqlsrv')
            ->join_raw('GuildMember', '[GuildMember].[Name] = [Character].[Name] AND [GuildMember].[G_Status] = ?', [1]);
        $query->get();

        $this->assertSame([], $query->get_final_bindings());
        $this->assertSame('SELECT * FROM [Character]', $query->to_sql());
    }

    // ─── Execução (SQLite aceita [colchetes], `crases` e COLLATE NOCASE) ─────

    #[DataProvider('drivers')]
    public function test_join_with_collate_runs_and_matches_case_insensitively(string $driver): void
    {
        $this->seed($driver);

        // Sem COLLATE o SQLite compara em binário: 'mucrm' ≠ 'MUCRM'.
        $plain = $this->query($driver)
            ->select('Character.Name')
            ->join('Guild', 'Guild.G_Name', '=', 'Character.GuildName')
            ->get()->pluck('Name');

        $collated = $this->query($driver)
            ->select('Character.Name')
            ->join('Guild', 'Guild.G_Name', '=', 'Character.GuildName COLLATE NOCASE')
            ->order_by('Character.Name')
            ->get()->pluck('Name');

        $this->assertSame([], array_values($plain));
        $this->assertSame(['DLCorno', 'MagoX'], array_values($collated));
    }

    #[DataProvider('drivers')]
    public function test_join_raw_with_bindings_runs(string $driver): void
    {
        $this->seed($driver);

        $rows = $this->query($driver)
            ->select('Character.Name')
            ->select_raw('? AS tag', ['vip'])
            ->join_raw('GuildMember', $this->q($driver, 'GuildMember.Name') . ' = ' . $this->q($driver, 'Character.Name') . ' AND ' . $this->q($driver, 'GuildMember.G_Status') . ' = ?', [1])
            ->where('Character.cLevel', '>=', 100)
            ->order_by('Character.Name')
            ->get();

        $this->assertSame(['MagoX'], array_values($rows->pluck('Name')));
        $this->assertSame(['vip'], array_values($rows->pluck('tag')));
    }

    #[DataProvider('drivers')]
    public function test_left_join_raw_keeps_rows_without_match(string $driver): void
    {
        $this->seed($driver);

        $rows = $this->query($driver)
            ->select('Character.Name', 'GuildMember.G_Status')
            ->left_join_raw('GuildMember', $this->q($driver, 'GuildMember.Name') . ' = ' . $this->q($driver, 'Character.Name') . ' AND ' . $this->q($driver, 'GuildMember.G_Status') . ' = ?', [1])
            ->order_by('Character.Name')
            ->get();

        $this->assertSame(['DLCorno', 'LevelUP', 'MagoX'], array_values($rows->pluck('Name')));
        $this->assertSame([null, null, 1], array_map(static fn ($v) => $v === null ? null : (int) $v, array_values($rows->pluck('G_Status'))));
    }

    #[DataProvider('drivers')]
    public function test_count_and_exists_send_the_join_bindings(string $driver): void
    {
        $this->seed($driver);

        $build = fn () => $this->query($driver)
            ->join_raw('GuildMember', $this->q($driver, 'GuildMember.Name') . ' = ' . $this->q($driver, 'Character.Name') . ' AND ' . $this->q($driver, 'GuildMember.G_Status') . ' = ?', [0])
            ->where('Character.cLevel', '>', 50)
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
            ->select('Character.Name')
            ->join_raw('GuildMember', '`GuildMember`.`Name` = `Character`.`Name` AND `GuildMember`.`G_Status` = ?', [0])
            ->first();

        $this->assertSame('DLCorno', $row->Name);
    }

    /**
     * Character.GuildName em minúsculas e Guild.G_Name em maiúsculas: o JOIN
     * só casa com COLLATE NOCASE.
     */
    private function seed(string $driver): void
    {
        $pdo = $this->connection($driver);

        $pdo->exec('CREATE TABLE Character (Name TEXT PRIMARY KEY, GuildName TEXT, cLevel INTEGER)');
        $pdo->exec('CREATE TABLE Guild (G_Name TEXT PRIMARY KEY)');
        $pdo->exec('CREATE TABLE GuildMember (Name TEXT, G_Name TEXT, G_Status INTEGER)');

        $pdo->exec("INSERT INTO Character VALUES ('MagoX', 'mucrm', 400), ('DLCorno', 'mucrm', 120), ('LevelUP', NULL, 30)");
        $pdo->exec("INSERT INTO Guild VALUES ('MUCRM')");
        $pdo->exec("INSERT INTO GuildMember VALUES ('MagoX', 'MUCRM', 1), ('DLCorno', 'MUCRM', 0)");
    }
}
