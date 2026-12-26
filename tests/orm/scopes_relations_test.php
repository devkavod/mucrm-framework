<?php

namespace MUCRM\Tests\orm;

use MUCRM\engine\core\config;
use MUCRM\engine\eloquent\builder;
use MUCRM\engine\eloquent\container;
use MUCRM\engine\eloquent\model;
use MUCRM\engine\support\crypt;
use MUCRM\Tests\orm\scoped\{customer_status, priority, sc_attachment, sc_bad_scope, sc_customer, sc_department, sc_invoice, sc_missing_enum, sc_plain_enum, tenant};
use MUCRM\Tests\support\fake_pdo;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/models/scoped_models.php';

/**
 * Escopos locais e globais, has_many_through, polimórficas (morph_many,
 * morph_one, morph_to) e casts encrypted/enum.
 *
 * SQLite em memória com a gramática MySQL (fake_pdo). O escopo global é o da
 * empresa (company_id), como num sistema multiempresa.
 */
class scopes_relations_test extends TestCase
{
    private fake_pdo $pdo;

    protected function setUp(): void
    {
        tenant::$company = 1;
        model::flush_morph_map();
        model::flush_model_cache();

        $this->pdo = new fake_pdo('mysql');
        container::set('db', $this->pdo);

        $this->pdo->exec('CREATE TABLE sc_customers (id INTEGER PRIMARY KEY, company_id INTEGER, name TEXT, status TEXT, segment TEXT, priority INTEGER NULL, document TEXT NULL, tags TEXT NULL)');
        $this->pdo->exec('CREATE TABLE sc_invoices (id INTEGER PRIMARY KEY, company_id INTEGER, customer_id INTEGER, status TEXT, total INTEGER, deleted_at TEXT NULL)');
        $this->pdo->exec('CREATE TABLE sc_attachments (id INTEGER PRIMARY KEY, attachable_type TEXT NULL, attachable_id INTEGER NULL, file_name TEXT)');
        $this->pdo->exec('CREATE TABLE sc_departments (id INTEGER PRIMARY KEY, code TEXT, name TEXT)');
        $this->pdo->exec('CREATE TABLE sc_employees (id INTEGER PRIMARY KEY, department_id INTEGER, dept_code TEXT, badge TEXT, name TEXT, deleted_at TEXT NULL)');
        $this->pdo->exec('CREATE TABLE sc_time_entries (id INTEGER PRIMARY KEY, employee_id INTEGER, badge TEXT, hours INTEGER)');

        // Empresa 1: Acme (ativo, varejo), Beta (inativo, varejo), Cora (ativo, industria).
        // Empresa 2: Delta (ativo, varejo).
        $this->pdo->exec("INSERT INTO sc_customers (id, company_id, name, status, segment) VALUES
            (1, 1, 'Acme', 'active', 'varejo'), (2, 1, 'Beta', 'inactive', 'varejo'),
            (3, 1, 'Cora', 'active', 'industria'), (4, 2, 'Delta', 'active', 'varejo')");

        // A fatura 13 é da empresa 2, mas aponta para o cliente 1 (dado sujo de propósito).
        $this->pdo->exec("INSERT INTO sc_invoices VALUES
            (10, 1, 1, 'paid', 100, NULL), (11, 1, 1, 'open', 200, NULL), (12, 1, 1, 'paid', 999, '2026-01-01'),
            (13, 2, 1, 'paid', 5000, NULL), (14, 1, 2, 'paid', 300, NULL), (15, 2, 4, 'paid', 700, NULL)");

        $this->pdo->reset_statements();
    }

    protected function tearDown(): void
    {
        config::set('system.app_key', '');
        tenant::$company = 1;
        model::flush_morph_map();
        model::strict_mode(false);
    }

    private function names(iterable $models): array
    {
        $names = [];

        foreach ($models as $model) {
            $names[] = $model->name;
        }

        return $names;
    }

    // ─── Escopo global ──────────────────────────────────────────────────────

    public function test_global_scope_applies_to_reads_and_aggregates(): void
    {
        $this->assertSame(['Acme', 'Beta', 'Cora'], $this->names(sc_customer::query()->order_by('id')->get()));
        $this->assertSame(3, sc_customer::query()->count());
        $this->assertNull(sc_customer::find(4), 'cliente de outra empresa não é encontrado pelo id');
        $this->assertSame('Acme', sc_customer::find(1)->name);
        $this->assertSame([1, 2, 3], sc_customer::query()->order_by('id')->pluck('id'));
        $this->assertSame(600, sc_invoice::query()->sum('total'), 'escopo + soft delete');
        $this->assertTrue(sc_customer::where('name', 'Acme')->exists());
        $this->assertFalse(sc_customer::where('name', 'Delta')->exists());

        $page = sc_customer::query()->order_by('id')->paginate(2, 2);
        $this->assertSame(3, $page->total);
        $this->assertSame(['Cora'], $this->names($page->items));

        // O escopo lê a empresa atual a cada consulta.
        tenant::$company = 2;
        $this->assertSame(['Delta'], $this->names(sc_customer::query()->get()));
        $this->assertSame(5700, sc_invoice::query()->sum('total'));
    }

    public function test_find_always_reads_the_database_and_respects_the_company(): void
    {
        tenant::$company = 2;
        $this->assertSame('Delta', sc_customer::find(4)->name);

        tenant::$company = 1;
        $this->assertNull(sc_customer::find(4), 'o find() não pode devolver o cliente da outra empresa');

        // Model sem escopo global: também consulta o banco a cada find().
        $this->pdo->exec("INSERT INTO sc_attachments VALUES (1, NULL, NULL, 'a.pdf')");
        $first = sc_attachment::find(1);
        $this->pdo->reset_statements();
        $this->assertSame($first->file_name, sc_attachment::find(1)->file_name);
        $this->assertCount(1, $this->pdo->statements);

        $this->pdo->exec("UPDATE sc_attachments SET file_name = 'b.pdf' WHERE id = 1");
        $this->assertSame('b.pdf', sc_attachment::find(1)->file_name);
        $this->assertSame('b.pdf', $first->refresh()->file_name);
    }

    public function test_or_where_never_escapes_the_company(): void
    {
        $names = $this->names(sc_customer::where('name', 'Acme')->or_where('name', 'Delta')->order_by('id')->get());
        $this->assertSame(['Acme'], $names);

        $sql = sc_customer::where('name', 'Acme')->or_where('name', 'Delta')->to_sql();
        $this->assertSame('SELECT * FROM `sc_customers` WHERE (`company_id` = ?) AND (`name` = ? OR `name` = ?)', $sql);

        $this->assertSame(
            'SELECT * FROM `sc_invoices` WHERE (`company_id` = ?) AND (`status` = ? OR `total` > ?) AND `sc_invoices`.`deleted_at` IS NULL',
            sc_invoice::where('status', 'paid')->or_where('total', '>', 1)->to_sql()
        );

        $this->assertSame(1, sc_customer::where('segment', 'industria')->or_where('company_id', 2)->count());
    }

    public function test_without_global_scope(): void
    {
        $this->assertSame(4, sc_customer::without_global_scope('company')->count());
        $this->assertSame(4, sc_customer::without_global_scopes()->count());
        $this->assertSame(3, sc_customer::without_global_scopes(['other'])->count());

        // Bindings certos depois de tirar o escopo, com condições já adicionadas.
        $active = sc_customer::where('status', 'active')->without_global_scope('company')->order_by('id')->get();
        $this->assertSame(['Acme', 'Cora', 'Delta'], $this->names($active));

        $q = sc_customer::where('status', 'active');
        $this->assertSame(['company'], $q->applied_global_scopes());
        $q->without_global_scope('company');
        $this->assertSame([], $q->applied_global_scopes());
        $this->assertSame(['active'], $q->get_final_bindings());

        // Continua sem o escopo depois do reset (get() limpa a consulta).
        $q->get();
        $this->assertSame([], $q->applied_global_scopes());

        $this->assertTrue(sc_customer::has_global_scope('company'));
        $this->assertFalse(sc_customer::has_global_scope('branch'));
    }

    public function test_where_has_eager_and_count_respect_related_scope(): void
    {
        // Só a fatura 13 (empresa 2) passaria de 1000: com o escopo, nenhum cliente.
        $this->assertSame([], $this->names(sc_customer::where_has('invoices', fn ($q) => $q->where('total', '>', 1000))->get()));
        $this->assertSame(['Acme', 'Beta'], $this->names(sc_customer::where_has('invoices', fn ($q) => $q->where('status', 'paid'))->order_by('id')->get()));
        $this->assertSame(['Cora'], $this->names(sc_customer::where_doesnt_have('invoices')->get()));

        $customers = sc_customer::query()->with('invoices')->order_by('id')->get();
        $this->assertSame([10, 11], array_map(fn ($i) => (int) $i->id, $customers->first()->invoices->get_items()));

        $counted = sc_customer::query()->with_count('invoices')->order_by('id')->get();
        $this->assertSame([2, 1, 0], array_map(fn ($c) => $c->invoices_count, $counted->get_items()), 'with_count conta com escopo e soft delete');

        // Lazy também.
        $acme = sc_customer::find(1);
        $this->assertSame(300, (int) array_sum(array_map(fn ($i) => $i->total, $acme->invoices->get_items())));
        $this->assertSame(1, $acme->invoices()->paid()->count());
    }

    public function test_mass_writes_stay_inside_company_and_need_a_condition(): void
    {
        sc_customer::where('segment', 'varejo')->update(['segment' => 'atacado']);
        $this->assertSame('varejo', $this->pdo->query('SELECT segment FROM sc_customers WHERE id = 4')->fetchColumn());
        $this->assertSame(2, (int) $this->pdo->query("SELECT COUNT(*) FROM sc_customers WHERE segment = 'atacado'")->fetchColumn());

        sc_customer::query()->destroy(4);
        $this->assertSame(4, (int) $this->pdo->query('SELECT COUNT(*) FROM sc_customers')->fetchColumn(), 'destroy(id) de outra empresa não apaga');

        foreach (['update' => fn () => sc_customer::query()->update(['name' => 'x']), 'destroy' => fn () => sc_customer::query()->destroy(), 'increment' => fn () => sc_customer::query()->increment('priority')] as $label => $call) {
            try {
                $call();
                $this->fail("{$label} só com o escopo deveria ser recusado");
            } catch (\Exception $e) {
                $this->assertStringContainsString('sem WHERE', $e->getMessage());
            }
        }
    }

    public function test_save_and_delete_by_key_ignore_scope(): void
    {
        $acme = sc_customer::find(1);

        tenant::$company = 2;
        $acme->name = 'Acme Ltda';
        $this->assertTrue($acme->save());
        $this->assertSame('Acme Ltda', $this->pdo->query('SELECT name FROM sc_customers WHERE id = 1')->fetchColumn());

        tenant::$company = 1;
        $invoice = sc_invoice::find(10);
        tenant::$company = 2;
        $invoice->delete();
        $this->assertNotNull($this->pdo->query('SELECT deleted_at FROM sc_invoices WHERE id = 10')->fetchColumn());
    }

    public function test_chunk_and_first_or_create_keep_scope(): void
    {
        $seen = [];
        sc_customer::where('name', 'Acme')->or_where('name', 'Delta')->chunk_by_id(1, function ($rows) use (&$seen) {
            $seen[] = $rows->first()->name;
        });
        $this->assertSame(['Acme'], $seen);

        $found = sc_customer::first_or_create(['name' => 'Delta'], ['company_id' => 1, 'status' => 'active', 'segment' => 'varejo']);
        $this->assertNotSame(4, (int) $found->id, 'o Delta da empresa 2 não é "encontrado"');
        $this->assertSame(1, (int) $found->company_id);
    }

    public function test_scope_must_only_add_conditions_and_pivot_tables_drop_it(): void
    {
        try {
            sc_bad_scope::query();
            $this->fail('escopo com JOIN deveria falhar');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('só pode adicionar condições', $e->getMessage());
        }

        $q = sc_customer::query()->table('sc_pivot');
        $this->assertSame([], $q->applied_global_scopes());
        $this->assertSame([], $q->get_final_bindings());
    }

    // ─── Escopo local ───────────────────────────────────────────────────────

    public function test_local_scopes(): void
    {
        $this->assertSame(['Acme', 'Cora'], $this->names(sc_customer::active()->order_by('id')->get()));
        $this->assertSame(['Acme'], $this->names(sc_customer::active()->segment('varejo')->get()));
        $this->assertSame(['Beta', 'Cora'], $this->names(sc_customer::named('Beta', 'Cora', 'Delta')->order_by('id')->get()), 'escopo protected');
        $this->assertSame(2, sc_customer::total_active());
        $this->assertSame(1, sc_customer::where('segment', 'varejo')->active()->count());

        // Escopo pela relação.
        $this->assertSame([10], array_map(fn ($i) => (int) $i->id, sc_customer::find(1)->invoices()->paid()->get()->get_items()));

        try {
            sc_customer::query()->archived();
            $this->fail('método inexistente');
        } catch (\BadMethodCallException $e) {
            $this->assertStringContainsString('scope_archived', $e->getMessage());
        }

        $this->expectException(\BadMethodCallException::class);
        (new builder($this->pdo, 'sc_customers'))->active();
    }

    // ─── has_many_through ───────────────────────────────────────────────────

    private function seed_departments(): void
    {
        $this->pdo->exec("INSERT INTO sc_departments VALUES (1, 'FIN', 'Financeiro'), (2, 'TI', 'Tecnologia'), (3, 'RH', 'Pessoas')");
        $this->pdo->exec("INSERT INTO sc_employees VALUES
            (100, 1, 'FIN', 'B-100', 'Ana', NULL), (101, 1, 'FIN', 'B-101', 'Bruno', NULL),
            (102, 2, 'TI', 'B-102', 'Carla', NULL), (103, 2, 'TI', 'B-103', 'Davi', '2026-02-01')");
        $this->pdo->exec("INSERT INTO sc_time_entries VALUES
            (1, 100, 'B-100', 8), (2, 100, 'B-100', 4), (3, 101, 'B-101', 6),
            (4, 102, 'B-102', 9), (5, 103, 'B-103', 7)");
        $this->pdo->reset_statements();
    }

    public function test_has_many_through_lazy_eager_where_has_and_count(): void
    {
        $this->seed_departments();

        $finance = sc_department::find(1);
        $ids     = array_map(fn ($e) => (int) $e->id, $finance->time_entries->get_items());
        sort($ids);
        $this->assertSame([1, 2, 3], $ids);
        $this->assertSame(
            'SELECT `sc_time_entries`.* FROM `sc_time_entries` INNER JOIN `sc_employees` ON `sc_employees`.`id` = `sc_time_entries`.`employee_id` WHERE `sc_employees`.`department_id` = ? AND `sc_employees`.`deleted_at` IS NULL',
            end($this->pdo->statements)
        );

        // Funcionário excluído (Davi) não traz os lançamentos; o id é o do lançamento, não o do funcionário.
        $it = sc_department::find(2);
        $this->assertSame([4], array_map(fn ($e) => (int) $e->id, $it->time_entries->get_items()));
        $this->assertSame(9, sc_department::find(2)->time_entries()->sum('hours'));

        $this->pdo->reset_statements();
        $all = sc_department::query()->with('time_entries')->order_by('id')->get();
        $this->assertCount(2, $this->pdo->statements, 'departamentos + uma consulta para os lançamentos');
        $this->assertSame([[1, 2, 3], [4], []], array_map(fn ($d) => $this->sorted_ids($d->time_entries), $all->get_items()));

        $this->assertSame(['Financeiro', 'Tecnologia'], $this->names(sc_department::where_has('time_entries', fn ($q) => $q->where('hours', '>=', 6))->order_by('id')->get()));
        $this->assertSame(['Financeiro'], $this->names(sc_department::where_has('time_entries', fn ($q) => $q->where('hours', '<', 5))->get()));
        $this->assertSame(['Pessoas'], $this->names(sc_department::where_doesnt_have('time_entries')->get()));

        $counted = sc_department::query()->with_count('time_entries')->order_by('id')->get();
        $this->assertSame([3, 1, 0], array_map(fn ($d) => $d->time_entries_count, $counted->get_items()));

        // Chaves fora do padrão.
        $this->assertSame([1, 2, 3], $this->sorted_ids(sc_department::find(1)->entries_by_code));
        $this->assertSame([[1, 2, 3], [4], []], array_map(
            fn ($d) => $this->sorted_ids($d->entries_by_code),
            sc_department::query()->with('entries_by_code')->order_by('id')->get()->get_items()
        ));
    }

    private function sorted_ids(iterable $models): array
    {
        $ids = [];

        foreach ($models as $model) {
            $ids[] = (int) $model->id;
        }

        sort($ids);

        return $ids;
    }

    public function test_has_many_through_new_parent_has_nothing(): void
    {
        $this->seed_departments();

        $this->assertSame([], (new sc_department(['name' => 'Novo']))->time_entries->get_items());
    }

    // ─── Polimórficas ───────────────────────────────────────────────────────

    private function seed_attachments(): void
    {
        $customer = sc_customer::class;
        $invoice  = sc_invoice::class;

        // Cliente 1 e fatura 1 têm o mesmo id de dono: o tipo é o que separa.
        $this->pdo->exec("INSERT INTO sc_invoices VALUES (1, 1, 3, 'open', 50, NULL)");
        $this->pdo->exec("INSERT INTO sc_attachments VALUES
            (1, '{$customer}', 1, 'contrato.pdf'), (2, '{$customer}', 1, 'rg.png'),
            (3, '{$invoice}', 1, 'nota.xml'), (4, '{$customer}', 3, 'proposta.pdf'),
            (5, '{$customer}', 4, 'delta.pdf'), (6, NULL, NULL, 'solto.txt'),
            (7, '{$invoice}', 10, 'boleto.pdf')");
        $this->pdo->reset_statements();
    }

    private function files(iterable $attachments): array
    {
        return array_map(fn ($a) => $a->file_name, is_array($attachments) ? $attachments : $attachments->get_items());
    }

    public function test_morph_many_lazy_eager_and_type_isolation(): void
    {
        $this->seed_attachments();

        $acme = sc_customer::find(1);
        $this->assertSame(['contrato.pdf', 'rg.png'], $this->files($acme->attachments));
        $this->assertSame(['nota.xml'], $this->files(sc_invoice::find(1)->attachments), 'mesmo id, outro tipo');

        $this->pdo->reset_statements();
        $customers = sc_customer::query()->with('attachments')->order_by('id')->get();
        $this->assertCount(2, $this->pdo->statements, 'uma consulta de anexos para a lista toda');
        $this->assertSame([['contrato.pdf', 'rg.png'], [], ['proposta.pdf']], array_map(fn ($c) => $this->files($c->attachments), $customers->get_items()));
        $this->assertStringContainsString('`sc_attachments`.`attachable_type` = ?', end($this->pdo->statements));

        $this->assertSame(['Acme', 'Cora'], $this->names(sc_customer::where_has('attachments', fn ($q) => $q->where('file_name', 'like', '%.pdf'))->order_by('id')->get()));
        $this->assertSame([2, 0, 1], array_map(fn ($c) => $c->attachments_count, sc_customer::query()->with_count('attachments')->order_by('id')->get()->get_items()));

        // morph_one.
        $this->assertSame('contrato.pdf', sc_customer::find(1)->logo->file_name);
        $this->assertSame(['contrato.pdf', null, 'proposta.pdf'], array_map(fn ($c) => $c->logo?->file_name, sc_customer::query()->with('logo')->order_by('id')->get()->get_items()));
    }

    public function test_morph_many_create_and_morph_map_alias(): void
    {
        model::morph_map(['customer' => sc_customer::class, 'invoice' => sc_invoice::class]);

        $acme = sc_customer::find(1);
        $file = $acme->attachments()->create(['file_name' => 'aditivo.pdf']);

        $this->assertSame('customer', $file->attachable_type);
        $this->assertSame(1, (int) $file->attachable_id);
        $this->assertSame(['customer', '1'], array_map('strval', $this->pdo->query("SELECT attachable_type, attachable_id FROM sc_attachments WHERE file_name = 'aditivo.pdf'")->fetch(\PDO::FETCH_NUM)));

        $this->assertSame('customer', $acme->get_morph_class());
        $this->assertSame(sc_invoice::class, model::resolve_morph_class('invoice'));
        $this->assertSame(['aditivo.pdf'], $this->files(sc_customer::find(1)->attachments));

        try {
            model::morph_map(['x' => \stdClass::class]);
            $this->fail('classe que não é model');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_morph_to_lazy_eager_and_associate(): void
    {
        $this->seed_attachments();

        $this->assertSame('Acme', sc_attachment::find(1)->attachable->name);
        $this->assertSame(50, (int) sc_attachment::find(3)->attachable->total);
        $this->assertNull(sc_attachment::find(6)->attachable, 'sem tipo');
        $this->assertNull(sc_attachment::find(5)->attachable, 'dono de outra empresa: o escopo do dono vale');

        $this->pdo->reset_statements();
        $all = sc_attachment::query()->with('attachable')->order_by('id')->get();
        $this->assertCount(3, $this->pdo->statements, 'anexos + uma consulta por tipo de dono');

        $owners = array_map(fn ($a) => $a->attachable === null ? null : get_class($a->attachable) . ':' . $a->attachable->id, $all->get_items());
        $this->assertSame([
            sc_customer::class . ':1', sc_customer::class . ':1', sc_invoice::class . ':1', sc_customer::class . ':3',
            null, null, sc_invoice::class . ':10',
        ], $owners);
        $this->assertSame($all->first()->attachable, $all->get_items()[1]->attachable, 'mesmo dono, mesma instância');

        // Restrição no eager vale para todos os tipos.
        $filtered = sc_attachment::query()->with(['attachable' => fn ($q) => $q->where('id', 1)])->order_by('id')->get();
        $this->assertSame([true, true, true, false], array_map(fn ($a) => $a->attachable !== null, array_slice($filtered->get_items(), 0, 4)));

        // associate / dissociate (sem salvar).
        $file = new sc_attachment(['file_name' => 'novo.pdf']);
        $file->attachable()->associate(sc_invoice::find(10));
        $this->assertSame(sc_invoice::class, $file->attachable_type);
        $this->assertSame(10, (int) $file->attachable_id);
        $this->assertSame(10, (int) $file->attachable->id);
        $file->save();
        $this->assertSame(10, (int) sc_attachment::find($file->id)->attachable->id);

        $file->attachable()->dissociate();
        $this->assertNull($file->attachable_type);
        $this->assertNull($file->attachable);
    }

    public function test_morph_to_errors(): void
    {
        $this->pdo->exec("INSERT INTO sc_attachments VALUES (1, 'fornecedor', 1, 'x.pdf')");

        try {
            sc_attachment::find(1)->attachable;
            $this->fail('tipo desconhecido');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('fornecedor', $e->getMessage());
        }

        try {
            sc_attachment::where_has('attachable', fn ($q) => $q)->get();
            $this->fail('where_has em morph_to');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('morph_to', $e->getMessage());
        }

        $this->pdo->exec('DELETE FROM sc_attachments');
        $this->pdo->exec("INSERT INTO sc_attachments VALUES (1, NULL, NULL, 'x.pdf'), (2, NULL, NULL, 'y.pdf')");
        $this->expectException(\LogicException::class);
        sc_attachment::query()->with_count('attachable')->get();
    }

    // ─── Casts encrypted e enum ─────────────────────────────────────────────

    public function test_encrypted_cast(): void
    {
        config::set('system.app_key', 'chave-do-teste-de-cast-0123456789');

        $customer = sc_customer::create(['company_id' => 1, 'name' => 'Eva', 'status' => 'active', 'segment' => 'varejo', 'document' => '123.456.789-09', 'tags' => ['vip', 'lgpd' => true]]);

        $raw = $this->pdo->query("SELECT document, tags FROM sc_customers WHERE name = 'Eva'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertStringNotContainsString('123.456', $raw['document']);
        $this->assertSame('123.456.789-09', crypt::decrypt_string($raw['document']));
        $this->assertSame(['vip', 'lgpd' => true], json_decode(crypt::decrypt_string($raw['tags']), true));

        $loaded = sc_customer::find($customer->id);
        $this->assertSame('123.456.789-09', $loaded->document);
        $this->assertSame(['vip', 'lgpd' => true], $loaded->tags);
        $this->assertFalse($loaded->is_dirty(), 'ler não suja o model');

        // Sem mudança, save() não grava; com mudança, grava cifrado de novo (IV novo).
        $this->pdo->reset_statements();
        $loaded->save();
        $this->assertSame([], array_filter($this->pdo->statements, fn ($s) => str_starts_with($s, 'UPDATE')));

        $loaded->document = '987.654.321-00';
        $loaded->save();
        $again = $this->pdo->query("SELECT document FROM sc_customers WHERE name = 'Eva'")->fetchColumn();
        $this->assertNotSame($raw['document'], $again);
        $this->assertSame('987.654.321-00', sc_customer::find($customer->id)->document);

        // null continua null.
        $loaded->document = null;
        $loaded->save();
        $this->assertNull($this->pdo->query("SELECT document FROM sc_customers WHERE name = 'Eva'")->fetchColumn());
        $this->assertNull(sc_customer::find($customer->id)->document);

        // Valor adulterado ou gravado sem cifra: erro com o nome do atributo.
        $this->pdo->exec("UPDATE sc_customers SET document = 'texto puro' WHERE name = 'Eva'");
        try {
            sc_customer::find($customer->id);
            $this->fail('valor sem cifra deveria falhar');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('[document]', $e->getMessage());
        }
    }

    public function test_enum_cast(): void
    {
        $acme = sc_customer::find(1);
        $this->assertSame(customer_status::active, $acme->status);
        $this->assertNull($acme->priority);

        $acme->status   = 'inactive';
        $acme->priority = priority::high;
        $this->assertSame(customer_status::inactive, $acme->status);
        $acme->save();

        $this->assertSame(['inactive', '2'], array_map('strval', $this->pdo->query('SELECT status, priority FROM sc_customers WHERE id = 1')->fetch(\PDO::FETCH_NUM)));

        $fresh = sc_customer::find(1);
        $this->assertSame(customer_status::inactive, $fresh->status);
        $this->assertSame(priority::high, $fresh->priority, 'enum de inteiro com o valor vindo do banco');
        $this->assertSame('{"status":"inactive","priority":2}', json_encode(['status' => $fresh->status, 'priority' => $fresh->priority]));

        // Enum na condição vira o valor.
        $this->assertSame(['Beta', 'Acme'], $this->names(sc_customer::where('status', customer_status::inactive)->order_by('name', 'DESC')->get()));

        $acme->priority = 1;
        $this->assertSame(priority::low, $acme->priority);

        foreach ([fn () => $acme->status = 'deleted', fn () => $acme->status = priority::low] as $bad) {
            try {
                $bad();
                $this->fail('valor fora do enum');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('[status]', $e->getMessage());
            }
        }

        try {
            sc_plain_enum::query()->first();
            $this->fail('enum sem valor');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('backed enum', $e->getMessage());
        }

        $this->expectException(\LogicException::class);
        sc_missing_enum::query()->first();
    }
}
