<?php

namespace MUCRM\Tests\orm;

use MUCRM\engine\core\config;
use MUCRM\engine\eloquent\concerns\has_uuids;
use MUCRM\engine\eloquent\model;
use MUCRM\engine\schema\blueprint;
use MUCRM\engine\schema\schema;
use MUCRM\Tests\support\live_database;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Relações polimórficas contra bancos REAIS (MySQL, SQL Server e PostgreSQL).
 *
 * A coluna do id do dono (noteable_id) é texto, como na auditoria: serve para dono
 * com chave numérica (clientes) e com UUID (fornecedores) na mesma tabela. O
 * PostgreSQL não compara texto com inteiro sozinho, então cada consulta (lazy, with,
 * with_count, where_has, doesnt_have e morph_to) precisa funcionar com os dois tipos.
 *
 * Cada teste cria um banco mucrm_t_morph_* só dele e apaga no final.
 */
class morph_live_test extends TestCase
{
    use live_database;

    protected function setUp(): void
    {
        model::flush_morph_map();
        config::set('system.debug', false);
    }

    protected function tearDown(): void
    {
        model::flush_morph_map();
        $this->live_drop();
    }

    #[DataProvider('live_drivers')]
    public function test_text_morph_id_with_numeric_and_uuid_owners(string $driver): void
    {
        $this->live_connect($driver, 'morph');
        $this->create_tables();

        model::morph_map(['customer' => live_mp_customer::class, 'supplier' => live_mp_supplier::class]);

        $mercado = live_mp_customer::create(['name' => 'Mercado Sol']);
        $padaria = live_mp_customer::create(['name' => 'Padaria Central']);
        live_mp_customer::create(['name' => 'Farmácia Boa Saúde']);
        $atacado = live_mp_supplier::create(['name' => 'Atacado Norte']);

        // create pela relação grava o tipo e a chave (inteira ou UUID) como texto.
        $mercado->notes()->create(['body' => 'Pediu boleto em 30 dias']);
        $mercado->notes()->create(['body' => 'Cliente desde 2019']);
        $padaria->notes()->create(['body' => 'Entrega só pela manhã']);
        $atacado->notes()->create(['body' => 'Contrato renovado']);

        // Lazy.
        $this->assertSame(['Pediu boleto em 30 dias', 'Cliente desde 2019'], $this->bodies($mercado->notes));
        $this->assertSame(['Contrato renovado'], $this->bodies($atacado->notes));
        $this->assertSame('Entrega só pela manhã', $padaria->last_note->body);

        // Eager (with), inclusive morph_one.
        $customers = live_mp_customer::query()->with(['notes', 'last_note'])->order_by('id')->get();
        $this->assertSame([2, 1, 0], array_map(fn ($c) => count($c->notes), $customers->get_items()));
        $this->assertSame('Cliente desde 2019', $customers->get_items()[0]->last_note->body);
        $this->assertNull($customers->get_items()[2]->last_note);

        $suppliers = live_mp_supplier::query()->with('notes')->get();
        $this->assertSame(['Contrato renovado'], $this->bodies($suppliers->get_items()[0]->notes));

        // with_count.
        $counted = live_mp_customer::query()->with_count('notes')->order_by('id')->get();
        $this->assertSame([2, 1, 0], array_map(fn ($c) => (int) $c->notes_count, $counted->get_items()));

        // where_has / doesnt_have.
        $this->assertSame(
            ['Mercado Sol'],
            live_mp_customer::query()->where_has('notes', fn ($q) => $q->where('body', 'like', '%boleto%'))->get()->pluck('name')
        );
        $this->assertSame(['Farmácia Boa Saúde'], array_values(live_mp_customer::query()->where_doesnt_have('notes')->get()->pluck('name')));
        $this->assertSame(['Atacado Norte'], array_values(live_mp_supplier::query()->where_has('notes', fn ($q) => $q)->get()->pluck('name')));

        // morph_to: lazy e eager, com dono numérico e UUID na mesma lista.
        $notes = live_mp_note::query()->with('noteable')->order_by('id')->get()->get_items();
        $this->assertSame(['Mercado Sol', 'Mercado Sol', 'Padaria Central', 'Atacado Norte'], array_map(fn ($n) => $n->noteable->name, $notes));
        $this->assertSame('Atacado Norte', live_mp_note::query()->order_by('id', 'DESC')->first()->noteable->name);
    }

    private function create_tables(): void
    {
        schema::create('live_mp_customers', function (blueprint $table) {
            $table->id();
            $table->string('name');
        });
        schema::create('live_mp_suppliers', function (blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
        });
        schema::create('live_mp_notes', function (blueprint $table) {
            $table->id();
            $table->string('noteable_type', 150);
            $table->string('noteable_id', 64);
            $table->string('body');
            $table->index(['noteable_type', 'noteable_id']);
        });
    }

    /** @return list<string> */
    private function bodies(iterable $notes): array
    {
        $out = [];

        foreach ($notes as $note) {
            $out[] = $note->body;
        }

        return $out;
    }
}

class live_mp_customer extends model
{
    protected string $table = 'live_mp_customers';
    protected bool $timestamps = false;
    protected $fillable = ['name'];

    public function notes()
    {
        return $this->morph_many(live_mp_note::class, 'noteable')->order_by('id');
    }

    public function last_note()
    {
        return $this->morph_one(live_mp_note::class, 'noteable')->order_by('id', 'DESC');
    }
}

class live_mp_supplier extends model
{
    use has_uuids;

    protected string $table = 'live_mp_suppliers';
    protected bool $timestamps = false;
    protected $fillable = ['name'];

    public function notes()
    {
        return $this->morph_many(live_mp_note::class, 'noteable')->order_by('id');
    }
}

class live_mp_note extends model
{
    protected string $table = 'live_mp_notes';
    protected bool $timestamps = false;
    protected $fillable = ['noteable_type', 'noteable_id', 'body'];

    public function noteable()
    {
        return $this->morph_to('noteable');
    }
}
