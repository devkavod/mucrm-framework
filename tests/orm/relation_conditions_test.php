<?php

namespace MUCRM\Tests\orm;

use MUCRM\engine\eloquent\model;
use MUCRM\Tests\support\any_database;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * As condições de uma relação valem em todo lugar (lazy, with, with_count, where_has) e um
 * or_where() nunca escapa da ligação com o pai.
 */
class relation_conditions_test extends TestCase
{
    use any_database;

    private function seed(string $driver): void
    {
        $this->open($driver, 'relcond');

        $this->make_table('rc_customers', ['name VARCHAR(50)', 'active INT', 'parent_id BIGINT NULL', 'updated_at VARCHAR(30) NULL', 'created_at VARCHAR(30) NULL']);
        $this->make_table('rc_orders', ['customer_id BIGINT', 'status VARCHAR(20)', 'total INT']);
        $this->make_table('rc_tags', ['name VARCHAR(50)']);
        $this->make_table('rc_customer_tag', ['customer_id BIGINT', 'tag_id BIGINT']);
        $this->make_table('rc_notes', ['noteable_type VARCHAR(50)', 'noteable_id VARCHAR(50)', 'body VARCHAR(50)']);

        // Ana (1) → Bia (2) e Caio (3); Caio → Duda (4).
        $this->pdo->exec("INSERT INTO rc_customers (name, active, parent_id) VALUES ('Ana', 1, NULL), ('Bia', 1, 1), ('Caio', 0, 1), ('Duda', 1, 3)");
        $this->pdo->exec("INSERT INTO rc_orders (customer_id, status, total) VALUES (1, 'paid', 10), (1, 'open', 20), (2, 'open', 30), (2, 'canceled', 40), (3, 'paid', 50)");
        $this->pdo->exec("INSERT INTO rc_tags (name) VALUES ('vip'), ('novo')");
        $this->pdo->exec('INSERT INTO rc_customer_tag (customer_id, tag_id) VALUES (1, 1), (1, 2), (2, 2)');
        $this->pdo->exec("INSERT INTO rc_notes (noteable_type, noteable_id, body) VALUES ('customer', '1', 'a'), ('customer', '1', 'b'), ('supplier', '2', 'c')");
        model::morph_map(['customer' => rc_customer::class]);
    }

    private function names(iterable $models): array
    {
        $names = [];

        foreach ($models as $model) {
            $names[] = $model->name;
        }

        sort($names);

        return $names;
    }

    #[DataProvider('databases')]
    public function test_conditions_of_the_relation_apply_everywhere(string $driver): void
    {
        $this->seed($driver);

        $this->assertCount(1, rc_customer::find(1)->paid_orders);

        $customers = rc_customer::query()->with(['paid_orders', 'open_or_canceled', 'vip_tags'])->with_count(['paid_orders', 'open_or_canceled', 'vip_tags'])->order_by('id')->get()->get_items();
        $this->assertSame([1, 0, 1, 0], array_map(static fn ($c) => count($c->paid_orders), $customers));
        $this->assertSame([1, 0, 1, 0], array_map(static fn ($c) => (int) $c->paid_orders_count, $customers));
        $this->assertSame([1, 2, 0, 0], array_map(static fn ($c) => count($c->open_or_canceled), $customers));
        $this->assertSame([1, 2, 0, 0], array_map(static fn ($c) => (int) $c->open_or_canceled_count, $customers));
        $this->assertSame([1, 0, 0, 0], array_map(static fn ($c) => count($c->vip_tags), $customers));
        $this->assertSame([1, 0, 0, 0], array_map(static fn ($c) => (int) $c->vip_tags_count, $customers));

        $this->assertSame(['Ana', 'Caio'], $this->names(rc_customer::query()->where_has('paid_orders', static fn ($q) => $q)->get()));
        $this->assertSame(['Bia', 'Duda'], $this->names(rc_customer::query()->where_doesnt_have('paid_orders')->get()));
        $this->assertSame(['Ana', 'Bia'], $this->names(rc_customer::query()->where_has('open_or_canceled', static fn ($q) => $q)->get()));
    }

    #[DataProvider('databases')]
    public function test_drop_deletes_the_single_record_but_never_the_parent(string $driver): void
    {
        $this->seed($driver);

        rc_customer::find(3)->only_order()->drop();
        $this->assertSame(0, rc_order::query()->where('customer_id', 3)->count(), 'has_one não apagou');
        $this->assertSame(4, rc_order::query()->count());

        rc_customer::find(1)->only_note()->drop();
        $this->assertSame(1, rc_note::query()->where('noteable_type', 'customer')->count(), 'morph_one não apagou');

        // Sem registro relacionado: não faz nada.
        rc_customer::find(4)->only_order()->drop();

        // Pela lista: apaga o pedido de cada cliente e depois os clientes.
        rc_customer::query()->where('id', 2)->get()->drop('only_order');
        $this->assertNull(rc_customer::find(2));
        $this->assertSame(1, rc_order::query()->where('customer_id', 2)->count());

        // belongs_to aponta para o pai: ele fica.
        rc_customer::find(4)->parent()->drop();
        $this->assertNotNull(rc_customer::find(3));
    }

    #[DataProvider('databases')]
    public function test_or_where_never_leaves_the_parent(string $driver): void
    {
        $this->seed($driver);

        // Lazy: (cliente) AND (a OR b).
        $this->assertCount(2, rc_customer::find(2)->orders()->where('status', 'open')->or_where('status', 'canceled')->get());

        $either = static fn ($q) => $q->where('status', 'canceled')->or_where('total', 40);
        $this->assertSame(['Bia'], $this->names(rc_customer::query()->where_has('orders', $either)->get()));
        $this->assertSame(['Ana', 'Caio', 'Duda'], $this->names(rc_customer::query()->where_doesnt_have('orders', $either)->get()));

        $loaded = rc_customer::query()->with(['orders' => $either])->order_by('id')->get()->get_items();
        $this->assertSame([0, 1, 0, 0], array_map(static fn ($c) => count($c->orders), $loaded));

        // Escopo local com OR junto de outra condição.
        $this->assertSame(['Ana'], $this->names(rc_customer::where('name', 'Ana')->ana_or_bia()->get()));

        // Gravação pela relação: só os pedidos deste cliente.
        rc_customer::find(2)->orders()->where('status', 'open')->or_where('status', 'paid')->destroy();
        $this->assertSame(['1', '1', '2', '3'], $this->column('SELECT customer_id FROM rc_orders ORDER BY id'));
    }

    #[DataProvider('databases')]
    public function test_table_related_to_itself(string $driver): void
    {
        $this->seed($driver);

        $this->assertSame(['Ana', 'Caio'], $this->names(rc_customer::query()->where_has('children', static fn ($q) => $q)->get()));
        $this->assertSame(['Bia', 'Duda'], $this->names(rc_customer::query()->where_doesnt_have('children')->get()));
        $this->assertSame(['Caio'], $this->names(rc_customer::query()->where_has('children', static fn ($q) => $q->where('name', 'Duda'))->get()));
        $this->assertSame(['Bia', 'Caio'], $this->names(rc_customer::query()->where_has('parent', static fn ($q) => $q->where('active', 1))->get()));
        // Sem pai também não tem pai ativo.
        $this->assertSame(['Ana', 'Duda'], $this->names(rc_customer::query()->where_doesnt_have('parent', static fn ($q) => $q->where('active', 1))->get()));
        // Neto da Ana: dois níveis da mesma tabela.
        $this->assertSame(['Duda'], $this->names(rc_customer::query()->where_has('parent', static fn ($q) => $q->where_has('parent', static fn ($p) => $p->where('name', 'Ana')))->get()));

        $counted = rc_customer::query()->with_count('children')->order_by('id')->get()->get_items();
        $this->assertSame([2, 0, 1, 0], array_map(static fn ($c) => (int) $c->children_count, $counted));
    }

    #[DataProvider('databases')]
    public function test_polymorphic_relation_keeps_the_type(string $driver): void
    {
        $this->seed($driver);

        $this->assertSame(['Ana'], $this->names(rc_customer::query()->where_has('notes', static fn ($q) => $q->where('body', 'a')->or_where('body', 'c'))->get()));
        $this->assertSame([2, 0, 0, 0], array_map(static fn ($c) => (int) $c->notes_count, rc_customer::query()->with_count('notes')->order_by('id')->get()->get_items()));
    }

    #[DataProvider('databases')]
    public function test_count_is_not_a_column(string $driver): void
    {
        $this->seed($driver);

        $ana = rc_customer::query()->with_count('orders')->where('name', 'Ana')->first();
        $this->assertFalse($ana->is_dirty());

        // Antes: UPDATE com a coluna orders_count, que não existe.
        $ana->name = 'Ana Lima';
        $this->assertTrue($ana->save());
        $this->assertSame('Ana Lima', $this->value('SELECT name FROM rc_customers WHERE id = 1'));

        $copy = $ana->replicate();
        $this->assertTrue($copy->save());
        $this->assertSame(1, (int) $copy->active, 'coluna fora do $fillable também é copiada');
        $this->assertGreaterThan(4, (int) $copy->id);
    }

    #[DataProvider('databases')]
    public function test_with_count_does_not_hide_a_mistake(string $driver): void
    {
        $this->seed($driver);

        foreach (['ordres', 'broken_orders'] as $relation) {
            try {
                rc_customer::query()->with_count($relation)->get();
                $this->fail("with_count({$relation}) devia falhar.");
            } catch (\PHPUnit\Framework\AssertionFailedError $e) {
                throw $e;
            } catch (\Throwable $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }

        $this->expectException(\InvalidArgumentException::class);
        rc_customer::query()->with_count(['orders' => static fn ($q) => $q]);
    }
}

class rc_customer extends model
{
    protected string $table = 'rc_customers';
    protected $fillable = ['name', 'parent_id'];

    public function orders()
    {
        return $this->has_many(rc_order::class, 'customer_id');
    }

    public function paid_orders()
    {
        return $this->has_many(rc_order::class, 'customer_id')->where('status', 'paid');
    }

    public function open_or_canceled()
    {
        return $this->has_many(rc_order::class, 'customer_id')->where('status', 'open')->or_where('status', 'canceled');
    }

    public function broken_orders()
    {
        return $this->has_many(rc_order::class, 'coluna_que_nao_existe');
    }

    public function vip_tags()
    {
        return $this->belongs_to_many(rc_tag::class, 'rc_customer_tag', 'customer_id', 'tag_id')->where('rc_tags.name', 'vip');
    }

    public function only_order()
    {
        return $this->has_one(rc_order::class, 'customer_id');
    }

    public function only_note()
    {
        return $this->morph_one(rc_note::class, 'noteable');
    }

    public function children()
    {
        return $this->has_many(self::class, 'parent_id');
    }

    public function parent()
    {
        return $this->belongs_to(self::class, 'parent_id');
    }

    public function notes()
    {
        return $this->morph_many(rc_note::class, 'noteable');
    }

    public function scope_ana_or_bia($query)
    {
        return $query->where('name', 'Ana')->or_where('name', 'Bia');
    }
}

class rc_order extends model
{
    protected string $table = 'rc_orders';
    protected bool $timestamps = false;
}

class rc_tag extends model
{
    protected string $table = 'rc_tags';
    protected bool $timestamps = false;
}

class rc_note extends model
{
    protected string $table = 'rc_notes';
    protected bool $timestamps = false;
}
