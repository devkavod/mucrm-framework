<?php

namespace MUCRM\Tests\schema;

use MUCRM\engine\schema\blueprint;
use MUCRM\engine\schema\builder_exception;
use MUCRM\engine\schema\schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * DDL gerado pelas gramáticas de schema (MySQL e SQL Server): tipos de chave,
 * chave estrangeira e colunas calculadas.
 */
class schema_grammar_test extends TestCase
{
    /** @return array<string, array{string}> */
    public static function drivers(): array
    {
        return ['mysql' => ['mysql'], 'sqlsrv' => ['sqlsrv']];
    }

    private function create_sql(string $driver, callable $columns): string
    {
        $blueprint = new blueprint('orders');
        $columns($blueprint);

        $statements = schema::compile($blueprint, $driver);

        $this->assertNotEmpty($statements);

        return $statements[0];
    }

    // ─── Chaves ──────────────────────────────────────────────────────────────

    public function test_mysql_foreign_id_has_same_type_as_id(): void
    {
        $sql = $this->create_sql('mysql', static function (blueprint $table): void {
            $table->id();
            $table->foreignId('user_id');
        });

        $this->assertStringContainsString('`id` BIGINT UNSIGNED AUTO_INCREMENT', $sql);
        $this->assertStringContainsString('`user_id` BIGINT UNSIGNED NOT NULL', $sql);
    }

    public function test_sqlsrv_foreign_id_has_same_type_as_id(): void
    {
        $sql = $this->create_sql('sqlsrv', static function (blueprint $table): void {
            $table->id();
            $table->foreignId('user_id');
        });

        $this->assertStringContainsString('[id] BIGINT IDENTITY(1,1)', $sql);
        $this->assertStringContainsString('[user_id] BIGINT NOT NULL', $sql);
    }

    public function test_mysql_unsigned_integer_matches_increments(): void
    {
        $sql = $this->create_sql('mysql', static function (blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('user_id');
        });

        $this->assertStringContainsString('`id` INT UNSIGNED AUTO_INCREMENT', $sql);
        $this->assertStringContainsString('`user_id` INT UNSIGNED NOT NULL', $sql);
    }

    // ─── Colunas calculadas ──────────────────────────────────────────────────

    public function test_mysql_stored_and_virtual_columns(): void
    {
        $sql = $this->create_sql('mysql', static function (blueprint $table): void {
            $table->decimal('price', 10, 2);
            $table->integer('qty');
            $table->decimal('total', 12, 2)->stored_as('price * qty');
            $table->string('label')->virtual_as("CONCAT('#', qty)")->nullable();
        });

        $this->assertStringContainsString(
            '`total` DECIMAL(12, 2) GENERATED ALWAYS AS (price * qty) STORED',
            $sql
        );
        $this->assertStringContainsString(
            "`label` VARCHAR(255) GENERATED ALWAYS AS (CONCAT('#', qty)) VIRTUAL",
            $sql
        );
    }

    public function test_sqlsrv_stored_and_virtual_columns(): void
    {
        $sql = $this->create_sql('sqlsrv', static function (blueprint $table): void {
            $table->decimal('price', 10, 2);
            $table->integer('qty');
            $table->decimal('total', 12, 2)->storedAs('price * qty');
            $table->string('label')->virtualAs("CONCAT('#', qty)");
        });

        $this->assertStringContainsString('[total] AS (price * qty) PERSISTED', $sql);
        $this->assertStringContainsString("[label] AS (CONCAT('#', qty))", $sql);
        $this->assertStringNotContainsString("[label] AS (CONCAT('#', qty)) PERSISTED", $sql);
    }

    public function test_sqlsrv_stored_column_as_primary_key(): void
    {
        $sql = $this->create_sql('sqlsrv', static function (blueprint $table): void {
            $table->integer('a');
            $table->integer('code')->stored_as('a * 10')->primary();
        });

        $this->assertStringContainsString('[code] AS (a * 10) PERSISTED NOT NULL PRIMARY KEY', $sql);
    }

    public function test_sqlsrv_virtual_column_cannot_be_primary_key(): void
    {
        $this->expectException(builder_exception::class);

        $this->create_sql('sqlsrv', static function (blueprint $table): void {
            $table->integer('a');
            $table->integer('code')->virtual_as('a * 10')->primary();
        });
    }

    public function test_sqlsrv_cannot_change_generated_column(): void
    {
        $blueprint = new blueprint('orders', 'table');
        $blueprint->decimal('total', 12, 2)->stored_as('price * qty')->change();

        $this->expectException(builder_exception::class);

        schema::compile($blueprint, 'sqlsrv');
    }

    #[DataProvider('drivers')]
    public function test_generated_column_rejects_default(string $driver): void
    {
        $this->expectException(builder_exception::class);
        $this->expectExceptionMessage('Coluna calculada [total]');

        $this->create_sql($driver, static function (blueprint $table): void {
            $table->decimal('total', 12, 2)->stored_as('price * qty')->default(0);
        });
    }

    // ─── Índice único em coluna nullable ─────────────────────────────────────

    public function test_sqlsrv_unique_nullable_column_gets_filtered_index(): void
    {
        $blueprint = new blueprint('queue_jobs');
        $blueprint->id();
        $blueprint->string('signature')->nullable()->unique();

        $sql = implode("\n", schema::compile($blueprint, 'sqlsrv'));

        $this->assertStringContainsString(
            'CREATE UNIQUE INDEX [queue_jobs_signature_unique] ON [queue_jobs] ([signature]) WHERE [signature] IS NOT NULL',
            $sql
        );
    }

    public function test_sqlsrv_unique_not_null_column_has_no_filter(): void
    {
        $blueprint = new blueprint('users');
        $blueprint->id();
        $blueprint->string('email')->unique();

        $sql = implode("\n", schema::compile($blueprint, 'sqlsrv'));

        $this->assertStringContainsString('CREATE UNIQUE INDEX [users_email_unique] ON [users] ([email])', $sql);
        $this->assertStringNotContainsString('WHERE', $sql);
    }

    public function test_sqlsrv_composite_unique_filters_only_nullable_columns(): void
    {
        $blueprint = new blueprint('links');
        $blueprint->integer('a');
        $blueprint->integer('b')->nullable();
        $blueprint->unique(['a', 'b']);

        $sql = implode("\n", schema::compile($blueprint, 'sqlsrv'));

        $this->assertStringContainsString('([a], [b]) WHERE [b] IS NOT NULL', $sql);
    }

    public function test_mysql_unique_nullable_column_is_unchanged(): void
    {
        $blueprint = new blueprint('queue_jobs');
        $blueprint->id();
        $blueprint->string('signature')->nullable()->unique();

        $sql = implode("\n", schema::compile($blueprint, 'mysql'));

        $this->assertStringContainsString('signature', $sql);
        $this->assertStringNotContainsString('IS NOT NULL', $sql);
    }

    #[DataProvider('drivers')]
    public function test_regular_column_keeps_default(string $driver): void
    {
        $sql = $this->create_sql($driver, static function (blueprint $table): void {
            $table->integer('qty')->default(1);
        });

        $this->assertStringContainsString('DEFAULT 1', $sql);
    }
}
