<?php

namespace MUCRM\Tests\orm;

use MUCRM\engine\eloquent\concerns\soft_deletes;
use MUCRM\engine\eloquent\model;
use MUCRM\engine\schema\blueprint;
use PHPUnit\Framework\Attributes\DataProvider;

class sd_product extends model
{
    use soft_deletes;

    protected string $table = 'sd_products';
    protected bool $timestamps = false;
    protected array $guarded = [];

    public function reviews()
    {
        return $this->has_many(sd_review::class, 'product_id', 'id');
    }
}

class sd_review extends model
{
    use soft_deletes;

    protected string $table = 'sd_reviews';
    protected bool $timestamps = false;
    protected array $guarded = [];
}

class sd_category extends model
{
    protected string $table = 'sd_categories';
    protected bool $timestamps = false;
    protected array $guarded = [];

    public function products()
    {
        return $this->has_many(sd_product::class, 'category_id', 'id');
    }
}

/** Coluna com outro nome e timestamps ligados. */
class sd_note extends model
{
    use soft_deletes;

    const DELETED_AT = 'removido_em';

    protected string $table = 'sd_notes';
    protected array $guarded = [];
}

/**
 * Soft delete: delete() marca deleted_at e as queries escondem os excluídos.
 */
class soft_deletes_test extends orm_case
{
    protected function boot(string $driver = 'mysql'): \MUCRM\Tests\support\fake_pdo
    {
        $pdo = parent::boot($driver);

        $pdo->exec('CREATE TABLE sd_categories (id INTEGER PRIMARY KEY, name TEXT)');
        $pdo->exec('CREATE TABLE sd_products (id INTEGER PRIMARY KEY, category_id INTEGER, name TEXT, price INTEGER, deleted_at TEXT NULL)');
        $pdo->exec('CREATE TABLE sd_reviews (id INTEGER PRIMARY KEY, product_id INTEGER, body TEXT, deleted_at TEXT NULL)');
        $pdo->exec('CREATE TABLE sd_notes (id INTEGER PRIMARY KEY, body TEXT, created_at TEXT, updated_at TEXT, removido_em TEXT NULL)');

        $pdo->exec("INSERT INTO sd_categories VALUES (1, 'Móveis')");
        $pdo->exec("INSERT INTO sd_products VALUES
            (1, 1, 'Mesa', 100, NULL),
            (2, 1, 'Cadeira', 50, NULL),
            (3, 1, 'Sofá', 900, '2026-01-01T10:00:00')");
        $pdo->exec("INSERT INTO sd_reviews VALUES (1, 1, 'boa', NULL), (2, 1, 'ruim', '2026-01-01T10:00:00'), (3, 3, 'ok', NULL)");
        $pdo->exec("INSERT INTO sd_notes VALUES (1, 'nota', NULL, NULL, NULL)");

        $pdo->reset_statements();

        return $pdo;
    }

    private function product_names($builder): array
    {
        return $this->names($builder->order_by('id')->get());
    }

    #[DataProvider('drivers')]
    public function test_queries_hide_deleted_rows(string $driver): void
    {
        $this->boot($driver);

        $this->assertSame(['Mesa', 'Cadeira'], $this->product_names(sd_product::query()));
        $this->assertSame(2, sd_product::query()->count());
        // find() usa first() (TOP 1 no SQL Server, que o SQLite não executa): conta pela chave.
        $this->assertSame(0, sd_product::where('id', 3)->count());
    }

    #[DataProvider('drivers')]
    public function test_with_deleted_and_only_deleted(string $driver): void
    {
        $this->boot($driver);

        $this->assertSame(['Mesa', 'Cadeira', 'Sofá'], $this->product_names(sd_product::with_deleted()));
        $this->assertSame(['Sofá'], $this->product_names(sd_product::only_deleted()));
        $this->assertSame(1, sd_product::only_deleted()->count());
    }

    #[DataProvider('drivers')]
    public function test_or_conditions_do_not_escape_the_filter(string $driver): void
    {
        $this->boot($driver);

        $names = $this->product_names(
            sd_product::where('name', 'Mesa')->or_where('name', 'Sofá')
        );

        $this->assertSame(['Mesa'], $names, 'O OR fica entre parênteses e o Sofá excluído não aparece.');
    }

    public function test_compiled_sql_wraps_user_conditions(): void
    {
        $this->boot('sqlsrv');

        $sql = sd_product::where('name', 'Mesa')->or_where('price', '>', 10)->to_sql();

        $this->assertStringContainsString('WHERE ([name] = ? OR [price] > ?) AND [sd_products].[deleted_at] IS NULL', $sql);
    }

    public function test_model_delete_marks_deleted_at(): void
    {
        $this->boot();

        $product = sd_product::find(1);
        $this->assertTrue($product->delete());

        $this->assertTrue($product->trashed());
        $this->assertTrue($product->exists_in_database());
        $this->assertNull(sd_product::find(1));

        $row = $this->pdo->query('SELECT deleted_at FROM sd_products WHERE id = 1')->fetchColumn();
        $this->assertNotEmpty($row, 'A linha continua no banco, só marcada.');
    }

    public function test_restore_brings_the_row_back(): void
    {
        $this->boot();

        $sofa = sd_product::with_deleted()->find(3);
        $this->assertTrue($sofa->trashed());

        $this->assertTrue($sofa->restore());
        $this->assertFalse($sofa->trashed());
        $this->assertSame('Sofá', sd_product::find(3)->name);
    }

    public function test_force_delete_removes_the_row(): void
    {
        $this->boot();

        $sofa = sd_product::only_deleted()->find(3);
        $this->assertTrue($sofa->force_delete());

        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM sd_products WHERE id = 3')->fetchColumn());
    }

    public function test_builder_destroy_soft_deletes(): void
    {
        $this->boot();

        $this->assertTrue(sd_product::where('price', '<', 60)->destroy());

        $this->assertSame(['Mesa'], $this->product_names(sd_product::query()));
        $this->assertSame(3, (int) $this->pdo->query('SELECT COUNT(*) FROM sd_products')->fetchColumn());
    }

    public function test_builder_restore_and_force_delete(): void
    {
        $this->boot();

        $this->assertTrue(sd_product::only_deleted()->where('id', 3)->restore());
        $this->assertSame(3, sd_product::query()->count());

        $this->assertTrue(sd_product::where('id', 2)->force_delete());
        $this->assertSame(2, (int) $this->pdo->query('SELECT COUNT(*) FROM sd_products')->fetchColumn());
    }

    public function test_builder_update_skips_deleted_rows(): void
    {
        $this->boot();

        sd_product::where('category_id', 1)->update(['price' => 1]);

        $prices = $this->pdo->query('SELECT price FROM sd_products ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame([1, 1, 900], array_map('intval', $prices));
    }

    public function test_relations_hide_deleted_rows(): void
    {
        $this->boot();

        $category = sd_category::find(1);
        $this->assertSame(['Mesa', 'Cadeira'], $this->names($category->products));

        $eager = sd_category::query()->with('products.reviews')->get()->first();
        $this->assertSame(['Mesa', 'Cadeira'], $this->names($eager->products));
        $this->assertSame(['boa'], $this->names($eager->products[0]->reviews, 'body'));

        // where_has só enxerga relacionados não excluídos.
        $withReviews = sd_product::with_deleted()->where_has('reviews', function ($q) {})->order_by('id')->get();
        $this->assertSame(['Mesa', 'Sofá'], $this->names($withReviews));
    }

    public function test_events_and_custom_column(): void
    {
        $this->boot();

        $log = [];
        sd_note::deleting(function () use (&$log) { $log[] = 'deleting'; });
        sd_note::deleted(function () use (&$log) { $log[] = 'deleted'; });
        sd_note::restoring(function () use (&$log) { $log[] = 'restoring'; });
        sd_note::restored(function () use (&$log) { $log[] = 'restored'; });

        $note = sd_note::find(1);
        $note->delete();

        $row = $this->pdo->query('SELECT removido_em, updated_at FROM sd_notes WHERE id = 1')->fetch(\PDO::FETCH_ASSOC);
        $this->assertNotEmpty($row['removido_em']);
        $this->assertNotEmpty($row['updated_at'], 'Com timestamps, a exclusão também atualiza updated_at.');
        $this->assertSame(0, sd_note::query()->count());

        $note->restore();
        $this->assertSame(1, sd_note::query()->count());
        $this->assertSame(['deleting', 'deleted', 'restoring', 'restored'], $log);
    }

    public function test_restore_requires_soft_deletes(): void
    {
        $this->boot();

        $this->expectException(\LogicException::class);
        sd_category::where('id', 1)->restore();
    }

    public function test_models_without_the_trait_are_unchanged(): void
    {
        $this->boot();

        $sql = sd_category::where('id', 1)->to_sql();
        $this->assertStringNotContainsString('deleted_at', $sql);
    }

    public function test_blueprint_soft_deletes_column(): void
    {
        $table = new blueprint('products');
        $table->soft_deletes();

        $columns = $table->columns;
        $this->assertSame('deleted_at', $columns[0]->name);
        $this->assertTrue($columns[0]->attributes['nullable']);
    }
}
