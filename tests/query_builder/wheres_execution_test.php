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

        $pdo->exec('CREATE TABLE IF NOT EXISTS Character (id INTEGER PRIMARY KEY, Name TEXT, AccountID TEXT, cLevel INTEGER, Class INTEGER, CtlCode INTEGER, Guild TEXT NULL, created_at TEXT)');
        $pdo->exec('CREATE TABLE IF NOT EXISTS GuildMember (Name TEXT, G_Name TEXT, G_Status INTEGER)');
        $pdo->exec('DELETE FROM Character');
        $pdo->exec('DELETE FROM GuildMember');

        $rows = [
            [1, 'MagoX', 'acc1', 400, 0, 0, 'MUCRM', '2025-01-10 10:00:00'],
            [2, 'LevelUP', 'acc2', 350, 16, 0, null, '2025-02-15 08:30:00'],
            [3, 'DLCorno', 'acc3', 120, 64, 0, 'MUCRM', '2025-02-15 23:59:00'],
            [4, 'GameMaster', 'admin', 400, 0, 32, null, '2024-12-31 12:00:00'],
            [5, 'Elfinha', 'acc5', 200, 32, 0, 'Arena', '2025-03-01 00:00:00'],
        ];

        $insert = $pdo->prepare('INSERT INTO Character VALUES (?, ?, ?, ?, ?, ?, ?, ?)');

        foreach ($rows as $row) {
            $insert->execute($row);
        }

        $member = $pdo->prepare('INSERT INTO GuildMember VALUES (?, ?, ?)');

        foreach ([['MagoX', 'MUCRM', 128], ['DLCorno', 'MUCRM', 0], ['Elfinha', 'Arena', 128]] as $row) {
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

        $this->assertSame(['MagoX', 'GameMaster'], $this->names($this->query($driver)->where('cLevel', 400)));
        $this->assertSame(['MagoX', 'LevelUP'], $this->names($this->query($driver)->where('Name', 'MagoX')->or_where('Name', 'LevelUP')));
        $this->assertSame(
            ['MagoX', 'LevelUP'],
            $this->names($this->query($driver)->where('CtlCode', 0)->where(function (builder $q) {
                $q->where('Class', 16)->or_where('cLevel', '>=', 400);
            }))
        );
    }

    #[DataProvider('drivers')]
    public function test_in_null_between_column(string $driver): void
    {
        $this->seed($driver);

        $this->assertSame(['MagoX', 'GameMaster', 'Elfinha'], $this->names($this->query($driver)->where_in('Class', [0, 32])));
        $this->assertSame(['LevelUP', 'DLCorno'], $this->names($this->query($driver)->where_not_in('Class', [0, 32])));
        $this->assertSame([], $this->names($this->query($driver)->where_in('Class', [])));
        $this->assertCount(5, $this->names($this->query($driver)->where_not_in('Class', [])));
        $this->assertSame(['LevelUP', 'GameMaster'], $this->names($this->query($driver)->where_null('Guild')));
        $this->assertSame(['MagoX', 'LevelUP', 'Elfinha'], $this->names($this->query($driver)->where_between('cLevel', [200, 350])->or_where('Name', 'MagoX')));
        $this->assertSame(['DLCorno', 'GameMaster'], $this->names($this->query($driver)->where_not_between('cLevel', [200, 350])->where('cLevel', '!=', 400)->or_where('CtlCode', 32)));
        $this->assertSame(['GameMaster'], $this->names($this->query($driver)->where_column('Class', '<', 'CtlCode')));
    }

    #[DataProvider('drivers')]
    public function test_exists_and_sub_with_bindings(string $driver): void
    {
        $this->seed($driver);

        $active = function (builder $q) {
            $q->table('GuildMember')->where_column('GuildMember.Name', 'Character.Name')->where('G_Status', 128);
        };

        $this->assertSame(
            ['MagoX'],
            $this->names($this->query($driver)->where('cLevel', '>', 300)->where_exists($active)->where('CtlCode', 0))
        );
        $this->assertSame(
            ['LevelUP', 'GameMaster'],
            $this->names($this->query($driver)->where_not_exists(fn (builder $q) => $q->table('GuildMember')->where_column('GuildMember.Name', 'Character.Name')))
        );
        $this->assertSame(
            ['MagoX', 'LevelUP', 'GameMaster'],
            $this->names($this->query($driver)->where_sub('cLevel', '>', function (builder $q) {
                $q->table('Character')->select_raw('AVG(cLevel) + ?', [10])->where('CtlCode', 0);
            }))
        );
        $this->assertSame(
            ['MagoX', 'DLCorno'],
            $this->names($this->query($driver)->where_sub('Name', 'IN', $this->query($driver, 'GuildMember')->select('Name')->where('G_Name', 'MUCRM')))
        );

        $this->assertSame(1, $this->query($driver)->where('cLevel', '>', 300)->where_exists($active)->where('CtlCode', 0)->count());
    }

    #[DataProvider('drivers')]
    public function test_like_any_all_none(string $driver): void
    {
        $this->seed($driver);

        $this->assertSame(['MagoX'], $this->names($this->query($driver)->where_like('Name', 'Mago%')));
        $this->assertSame(['LevelUP', 'GameMaster', 'Elfinha'], $this->names($this->query($driver)->where_not_like('Guild', 'MUC%')->or_where_null('Guild')));
        $this->assertSame(['GameMaster'], $this->names($this->query($driver)->where_any(['Name', 'AccountID'], 'LIKE', '%admin%')->or_where_any(['Name'], 'GameMaster')));
        $this->assertSame(['MagoX', 'GameMaster'], $this->names($this->query($driver)->where_all(['cLevel'], '>=', 400)));
        $this->assertSame(['LevelUP', 'DLCorno', 'Elfinha'], $this->names($this->query($driver)->where_none(['Name', 'AccountID'], 'LIKE', '%a%x%')->where_none(['Class'], 0)));
    }

    #[DataProvider('drivers')]
    public function test_update_and_destroy_respect_binding_order(string $driver): void
    {
        $pdo = $this->seed($driver);

        $updated = $this->query($driver)
            ->where('CtlCode', 0)
            ->where_exists(fn (builder $q) => $q->table('GuildMember')->where_column('GuildMember.Name', 'Character.Name')->where('G_Name', 'MUCRM'))
            ->where('cLevel', '<', 200)
            ->update(['cLevel' => 201]);

        $this->assertTrue($updated);
        $this->assertSame('201', (string) $pdo->query("SELECT cLevel FROM Character WHERE Name = 'DLCorno'")->fetchColumn());
        $this->assertSame('400', (string) $pdo->query("SELECT cLevel FROM Character WHERE Name = 'MagoX'")->fetchColumn());

        $this->query($driver)
            ->where_not_exists(fn (builder $q) => $q->table('GuildMember')->where_column('GuildMember.Name', 'Character.Name'))
            ->where('CtlCode', 32)
            ->destroy();

        $this->assertSame(['MagoX', 'LevelUP', 'DLCorno', 'Elfinha'], $this->names($this->query($driver)));
    }

    #[DataProvider('drivers')]
    public function test_null_variable_does_not_match_null_rows(string $driver): void
    {
        $this->seed($driver);

        // Uma variável nula por engano não pode "casar" linhas com a coluna NULL.
        $guild = null;

        $this->assertSame([], $this->names($this->query($driver)->where('Guild', $guild)));
        $this->assertSame(['LevelUP', 'GameMaster'], $this->names($this->query($driver)->where_null('Guild')));
    }

    public function test_where_date_executes_with_mysql_grammar(): void
    {
        $this->seed('mysql');

        // DATE() existe no MySQL e no SQLite: valida a comparação pelo dia ignorando a hora.
        $this->assertSame(['LevelUP', 'DLCorno'], $this->names($this->query('mysql')->where_date('created_at', '2025-02-15')));
        $this->assertSame(['MagoX', 'GameMaster'], $this->names($this->query('mysql')->where_date('created_at', '<', '2025-02-01')));
    }

    public function test_exists_check_with_bindings(): void
    {
        // exists() usa LIMIT 1 (MySQL); no SQL Server vira TOP 1, que o SQLite não executa.
        $this->seed('mysql');

        $this->assertTrue($this->query('mysql')->where_any(['Name', 'AccountID'], 'admin')->exists());
        $this->assertFalse($this->query('mysql')->where_in('Class', [99])->exists());
    }
}
