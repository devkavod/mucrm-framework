<?php

namespace MUCRM\Tests\database;

use MUCRM\engine\database\connection;
use MUCRM\engine\eloquent\builder;
use MUCRM\engine\support\str;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * UNIQUEIDENTIFIER e COLLATE contra um SQL Server REAL (opcional).
 *
 * Roda só com as variáveis de ambiente de cada driver:
 *
 *   MUCRM_TEST_SQLSRV_DSN="sqlsrv:Server=localhost;Database=tempdb;TrustServerCertificate=1"
 *                                       MUCRM_TEST_SQLSRV_USER  MUCRM_TEST_SQLSRV_PASS
 *   MUCRM_TEST_DBLIB_DSN="dblib:host=localhost:1433;dbname=tempdb;charset=UTF-8"
 *                                       MUCRM_TEST_DBLIB_USER   MUCRM_TEST_DBLIB_PASS
 *
 * O PDO nasce com as mesmas opções do framework (connection::pdo_options()).
 * Nenhum dado existente é alterado: as tabelas são criadas dentro de uma
 * transação que sofre ROLLBACK no final.
 */
class sqlserver_uuid_live_test extends TestCase
{
    private ?PDO $pdo = null;

    public static function live_drivers(): array
    {
        return ['sqlsrv' => ['sqlsrv'], 'dblib' => ['dblib']];
    }

    private function connect(string $driver): PDO
    {
        $prefix = 'MUCRM_TEST_' . strtoupper($driver);
        $dsn    = getenv("{$prefix}_DSN");

        if (!$dsn) {
            $this->markTestSkipped("Defina {$prefix}_DSN para testar contra um SQL Server real com {$driver}.");
        }

        if (!in_array($driver, PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped("A extensão pdo_{$driver} não está carregada.");
        }

        $this->pdo = new PDO(
            $dsn,
            getenv("{$prefix}_USER") ?: null,
            getenv("{$prefix}_PASS") ?: null,
            connection::pdo_options($driver, 30)
        );

        $this->pdo->beginTransaction();

        // Collations diferentes de propósito: o JOIN por nome só funciona com COLLATE.
        $this->pdo->exec('CREATE TABLE mucrm_t_owner (
            id UNIQUEIDENTIFIER NOT NULL PRIMARY KEY DEFAULT NEWID(),
            Name VARCHAR(20) COLLATE Latin1_General_CS_AS
        )');
        $this->pdo->exec('CREATE TABLE mucrm_t_item (
            id INT PRIMARY KEY,
            owner_id UNIQUEIDENTIFIER NULL,
            owner_name VARCHAR(20) COLLATE SQL_Latin1_General_CP1_CI_AS,
            title VARCHAR(20)
        )');

        return $this->pdo;
    }

    protected function tearDown(): void
    {
        if ($this->pdo && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }

        $this->pdo = null;
    }

    private function owners(): builder
    {
        return new builder($this->pdo, 'mucrm_t_owner');
    }

    private function items(): builder
    {
        return new builder($this->pdo, 'mucrm_t_item');
    }

    #[DataProvider('live_drivers')]
    public function test_uniqueidentifier_comes_back_as_text_with_the_same_value(string $driver): void
    {
        $this->connect($driver);
        $uuid = str::uuid();

        $this->owners()->insert(['id' => $uuid, 'Name' => 'MariaLima']);

        $row = $this->owners()->where('id', $uuid)->get()->first();

        // Texto de 36 caracteres (não os 16 bytes crus) e o mesmo valor enviado.
        // O SQL Server devolve em maiúsculas; o valor é o mesmo.
        $this->assertTrue(str::is_uuid($row->id), 'UNIQUEIDENTIFIER veio como ' . bin2hex((string) $row->id));
        $this->assertSame(strtolower($uuid), strtolower($row->id));
    }

    #[DataProvider('live_drivers')]
    public function test_value_read_from_the_database_works_as_parameter(string $driver): void
    {
        $this->connect($driver);
        $this->pdo->exec("INSERT INTO mucrm_t_owner (Name) VALUES ('Gerado')");

        // UUID gerado pelo banco (NEWID()), lido e usado de volta no WHERE e no UPDATE.
        $read = $this->owners()->where('Name', 'Gerado')->get()->first()->id;
        $this->assertTrue(str::is_uuid($read));

        $this->assertTrue($this->owners()->where('id', $read)->update(['Name' => 'Alterado']));
        $this->assertSame('Alterado', $this->owners()->where('id', $read)->get()->first()->Name);
        $this->assertSame(1, $this->owners()->where('id', strtolower($read))->count());
    }

    #[DataProvider('live_drivers')]
    public function test_update_of_the_uuid_column(string $driver): void
    {
        $this->connect($driver);
        [$old, $new] = [str::uuid(), str::uuid()];

        $this->owners()->insert(['id' => $old, 'Name' => 'Troca']);
        $this->owners()->where('id', $old)->update(['id' => $new]);

        $this->assertSame(0, $this->owners()->where('id', $old)->count());
        $this->assertSame(strtolower($new), strtolower($this->owners()->where('Name', 'Troca')->get()->first()->id));
    }

    #[DataProvider('live_drivers')]
    public function test_join_on_uniqueidentifier(string $driver): void
    {
        $this->connect($driver);
        [$a, $b] = [str::uuid(), str::uuid()];

        $this->owners()->insert(['id' => $a, 'Name' => 'A']);
        $this->owners()->insert(['id' => $b, 'Name' => 'B']);
        $this->items()->insert(['id' => 1, 'owner_id' => $a, 'owner_name' => 'a', 'title' => 'mesa']);
        $this->items()->insert(['id' => 2, 'owner_id' => $b, 'owner_name' => 'b', 'title' => 'anel']);

        $rows = $this->items()
            ->select('mucrm_t_item.title', 'mucrm_t_owner.id as owner_uuid')
            ->join('mucrm_t_owner', 'mucrm_t_owner.id', '=', 'mucrm_t_item.owner_id')
            ->where('mucrm_t_owner.id', $a)
            ->get();

        $this->assertSame(['mesa'], array_values($rows->pluck('title')));
        $this->assertSame(strtolower($a), strtolower($rows->first()->owner_uuid));
    }

    #[DataProvider('live_drivers')]
    public function test_join_with_collate_database_default(string $driver): void
    {
        $this->connect($driver);
        $this->owners()->insert(['id' => str::uuid(), 'Name' => 'MariaLima']);
        $this->items()->insert(['id' => 1, 'owner_id' => null, 'owner_name' => 'MariaLima', 'title' => 'mesa']);

        $rows = $this->items()
            ->select('mucrm_t_item.title')
            ->join('mucrm_t_owner', 'mucrm_t_owner.Name', '=', 'mucrm_t_item.owner_name COLLATE DATABASE_DEFAULT')
            ->get();

        $this->assertSame(['mesa'], array_values($rows->pluck('title')));

        // Sem COLLATE o SQL Server recusa: "Cannot resolve the collation conflict".
        $this->expectException(PDOException::class);
        $this->items()->join('mucrm_t_owner', 'mucrm_t_owner.Name', '=', 'mucrm_t_item.owner_name')->get();
    }

    #[DataProvider('live_drivers')]
    public function test_left_join_raw_with_bindings(string $driver): void
    {
        $this->connect($driver);
        $uuid = str::uuid();

        $this->owners()->insert(['id' => $uuid, 'Name' => 'MariaLima']);
        $this->items()->insert(['id' => 1, 'owner_id' => $uuid, 'owner_name' => 'MariaLima', 'title' => 'mesa']);
        $this->items()->insert(['id' => 2, 'owner_id' => null, 'owner_name' => 'Outro', 'title' => 'anel']);

        $rows = $this->items()
            ->select('mucrm_t_item.title', 'mucrm_t_owner.Name')
            ->select_raw('? AS tag', ['vip'])
            ->left_join_raw(
                'mucrm_t_owner',
                '[mucrm_t_owner].[id] = [mucrm_t_item].[owner_id] AND [mucrm_t_owner].[Name] = ? COLLATE DATABASE_DEFAULT',
                ['MariaLima']
            )
            ->where('mucrm_t_item.id', '>', 0)
            ->order_by('mucrm_t_item.id')
            ->get();

        $this->assertSame(['mesa', 'anel'], array_values($rows->pluck('title')));
        $this->assertSame(['MariaLima', null], array_values($rows->pluck('Name')));
        $this->assertSame(['vip', 'vip'], array_values($rows->pluck('tag')));
    }

    #[DataProvider('live_drivers')]
    public function test_paginate_with_join_raw_bindings(string $driver): void
    {
        $this->connect($driver);
        $uuid = str::uuid();
        $this->owners()->insert(['id' => $uuid, 'Name' => 'MariaLima']);

        foreach (range(1, 5) as $id) {
            $this->items()->insert(['id' => $id, 'owner_id' => $uuid, 'owner_name' => 'MariaLima', 'title' => "item{$id}"]);
        }

        // ROW_NUMBER() do SQL Server 2008: os bindings do JOIN ficam antes dos do WHERE.
        $page = $this->items()
            ->select('title')
            ->join_raw('mucrm_t_owner', '[mucrm_t_owner].[id] = [mucrm_t_item].[owner_id] AND [mucrm_t_owner].[Name] = ?', ['MariaLima'])
            ->where('mucrm_t_item.id', '>', 1)
            ->order_by('mucrm_t_item.id')
            ->paginate(2, 2);

        $this->assertSame(4, $page->total);
        $this->assertSame(['item4', 'item5'], array_values($page->items->pluck('title')));
    }
}
