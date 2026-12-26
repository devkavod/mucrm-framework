<?php

namespace MUCRM\Tests\schema;

use MUCRM\engine\schema\blueprint;
use MUCRM\engine\schema\schema;
use PHPUnit\Framework\TestCase;

/** SQL de change(), chaves e tipos em cada banco (só compila, não executa). */
class schema_change_test extends TestCase
{
    /** @return list<string> */
    private function alter(string $driver, callable $columns): array
    {
        $blueprint = new blueprint('orders', 'table');
        $columns($blueprint);

        return schema::compile($blueprint, $driver);
    }

    public function test_pgsql_change_describes_the_whole_column(): void
    {
        $this->assertSame(
            ['ALTER TABLE "orders" DROP CONSTRAINT IF EXISTS "orders_status_check", ALTER COLUMN "status" DROP DEFAULT, '
                . 'ALTER COLUMN "status" TYPE VARCHAR(40) USING "status"::TEXT, ALTER COLUMN "status" SET NOT NULL, ALTER COLUMN "status" SET DEFAULT \'new\''],
            $this->alter('pgsql', static fn (blueprint $table) => $table->string('status', 40)->default('new')->change())
        );

        [$sql] = $this->alter('pgsql', static fn (blueprint $table) => $table->enum('status', ['a', 'b'])->nullable()->change());
        $this->assertStringContainsString('ALTER COLUMN "status" DROP NOT NULL', $sql);
        $this->assertStringContainsString('ADD CONSTRAINT "orders_status_check" CHECK ("status" IN (\'a\', \'b\'))', $sql);

        // SERIAL não existe no ALTER COLUMN, e a sequência (o DEFAULT) fica.
        $this->assertSame(
            ['ALTER TABLE "orders" ALTER COLUMN "id" TYPE BIGINT'],
            $this->alter('pgsql', static fn (blueprint $table) => $table->big_increments('id')->change())
        );
    }

    public function test_sqlsrv_change_moves_the_default_and_the_check(): void
    {
        $sql = $this->alter('sqlsrv', static fn (blueprint $table) => $table->enum('status', ['a', 'bb'])->default('a')->change());

        $this->assertCount(5, $sql);
        $this->assertStringContainsString('sys.default_constraints', $sql[0]);
        $this->assertStringContainsString('sys.check_constraints', $sql[1]);
        $this->assertSame('ALTER TABLE [orders] ALTER COLUMN [status] NVARCHAR(2) NOT NULL', $sql[2]);
        $this->assertSame("ALTER TABLE [orders] ADD DEFAULT 'a' FOR [status]", $sql[3]);
        $this->assertSame("ALTER TABLE [orders] ADD CHECK ([status] IN ('a', 'bb'))", $sql[4]);
    }

    public function test_foreign_keys_and_primary(): void
    {
        $drop = static fn (blueprint $table) => $table->drop_foreign(['plan_id']);
        $this->assertSame(['ALTER TABLE `orders` DROP FOREIGN KEY `orders_plan_id_foreign`'], $this->alter('mysql', $drop));
        $this->assertSame(['ALTER TABLE "orders" DROP CONSTRAINT "orders_plan_id_foreign"'], $this->alter('pgsql', $drop));

        $restrict = static fn (blueprint $table) => $table->foreign('plan_id')->constrained('plans')->restrict_on_delete()->cascade_on_update();
        $this->assertStringEndsWith('ON DELETE NO ACTION ON UPDATE CASCADE', $this->alter('sqlsrv', $restrict)[0]);
        $this->assertStringEndsWith('ON DELETE RESTRICT ON UPDATE CASCADE', $this->alter('mysql', $restrict)[0]);

        // Sem nome: o banco procura a chave.
        $primary = static fn (blueprint $table) => $table->drop_primary();
        $this->assertStringContainsString('pg_constraint', $this->alter('pgsql', $primary)[0]);
        $this->assertStringContainsString('sys.key_constraints', $this->alter('sqlsrv', $primary)[0]);
    }

    public function test_ulid_and_backslash(): void
    {
        $ulid = static fn (blueprint $table) => $table->ulid('public_id');
        $this->assertStringContainsString('"public_id" CHAR(26)', $this->alter('pgsql', $ulid)[0]);
        $this->assertStringContainsString('[public_id] NCHAR(26)', $this->alter('sqlsrv', $ulid)[0]);
        $this->assertStringContainsString('`public_id` CHAR(36)', $this->alter('mysql', $ulid)[0]);

        $folder = static fn (blueprint $table) => $table->string('folder')->default('C:\\dados');
        $this->assertStringEndsWith("DEFAULT 'C:\\\\dados'", $this->alter('mysql', $folder)[0]);
        $this->assertStringEndsWith("DEFAULT 'C:\\dados'", $this->alter('pgsql', $folder)[0]);
    }
}
