<?php

namespace MUCRM\Tests\audit;

use MUCRM\engine\audit\audit;
use MUCRM\engine\core\config;
use MUCRM\engine\database\connection;
use MUCRM\engine\eloquent\container;
use MUCRM\engine\eloquent\model;
use MUCRM\engine\support\clock;
use MUCRM\engine\support\request_context;
use MUCRM\Tests\audit\models\{au_customer, au_order, au_status, au_user};
use MUCRM\Tests\support\fake_pdo;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/models/audit_models.php';

/**
 * Trait auditable e model audit: o que entra na trilha, o autor, o request_id, os
 * campos que nunca entram e a leitura por $cliente->audits.
 *
 * SQLite em memória com a gramática MySQL (fake_pdo).
 */
class audit_trail_test extends TestCase
{
    private fake_pdo $pdo;

    protected function setUp(): void
    {
        $this->pdo = new fake_pdo('mysql');
        container::set('db', connection::swap_for_test($this->pdo));

        model::flush_morph_map();
        model::flush_model_cache();
        request_context::end();
        audit::resolve_user_using(null);
        au_customer::$touchNotes = null;

        config::set('system.app_key', 'chave-de-teste-auditoria-0123456789abcdef');
        config::set('system.audit', null);

        self::create_tables($this->pdo);

        $this->pdo->exec("INSERT INTO au_users (id, name) VALUES (7, 'Marina Gerente'), (8, 'Paulo Financeiro')");
        $this->pdo->exec("INSERT INTO au_customers (id, name, email, cpf, credit_limit, password, last_seen, status, notes, created_at, updated_at)
            VALUES (1, 'Comercial Andrade', 'contato@andrade.com.br', '111.444.777-35', '5000.00', 'hash-antigo', '2026-01-01', 'active', NULL, '2026-01-01T08:00:00', '2026-01-01T08:00:00')");
    }

    protected function tearDown(): void
    {
        request_context::end();
        audit::resolve_user_using(null);
        clock::unfreeze();
        model::flush_morph_map();
        connection::flush();
        config::set('system.audit', null);
    }

    public static function create_tables(\PDO $pdo): void
    {
        $pdo->exec('CREATE TABLE audits (id INTEGER PRIMARY KEY AUTOINCREMENT, auditable_type TEXT, auditable_id TEXT, event TEXT,
            old_values TEXT NULL, new_values TEXT NULL, user_type TEXT NULL, user_id TEXT NULL, ip TEXT NULL, request_id TEXT NULL, created_at TEXT)');
        $pdo->exec('CREATE TABLE au_users (id INTEGER PRIMARY KEY, name TEXT)');
        $pdo->exec('CREATE TABLE au_customers (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, email TEXT NULL, cpf TEXT NULL,
            credit_limit TEXT NULL, password TEXT NULL, last_seen TEXT NULL, document TEXT NULL, status TEXT NULL, notes TEXT NULL,
            created_at TEXT NULL, updated_at TEXT NULL)');
        $pdo->exec('CREATE TABLE au_orders (id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT, status TEXT, total TEXT,
            created_at TEXT NULL, updated_at TEXT NULL, deleted_at TEXT NULL)');
        $pdo->exec('CREATE TABLE au_invoices (id INTEGER PRIMARY KEY AUTOINCREMENT, number TEXT, customer_cpf TEXT NULL, issued_at TEXT)');
        $pdo->exec('CREATE TABLE au_leads (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, cpf TEXT NULL, source TEXT NULL)');
        $pdo->exec('CREATE TABLE au_access_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, path TEXT, created_at TEXT)');
    }

    /** @return list<array<string, mixed>> Linhas cruas da tabela audits. */
    private function rows(): array
    {
        return $this->pdo->query('SELECT * FROM audits ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
    }

    private function customer(): au_customer
    {
        return au_customer::query()->find(1);
    }

    // ─── O pronto da seção 17: limite de crédito com antes, depois e autor ─────

    public function test_credit_limit_change_records_before_after_and_author(): void
    {
        request_context::start('req-limite-01');
        $manager = au_user::query()->find(7);

        audit::as_user($manager, function (): void {
            $customer               = $this->customer();
            $customer->credit_limit = '7500.00';
            $customer->save();
        });

        $rows = $this->rows();
        $this->assertCount(1, $rows);
        $this->assertSame(au_customer::class, $rows[0]['auditable_type']);
        $this->assertSame('1', (string) $rows[0]['auditable_id']);
        $this->assertSame('updated', $rows[0]['event']);
        $this->assertSame(['credit_limit' => '5000.00'], json_decode($rows[0]['old_values'], true));
        $this->assertSame(['credit_limit' => '7500.00'], json_decode($rows[0]['new_values'], true));
        $this->assertSame(au_user::class, $rows[0]['user_type']);
        $this->assertSame('7', (string) $rows[0]['user_id']);
        $this->assertSame('req-limite-01', $rows[0]['request_id']);
        $this->assertNull($rows[0]['ip'], 'no CLI não há IP');
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}$/', $rows[0]['created_at']);
    }

    public function test_audits_relation_reads_the_trail_in_order_with_changes_and_user(): void
    {
        $customer = $this->customer();

        audit::as_user(au_user::query()->find(7), static function () use ($customer): void {
            $customer->credit_limit = '7500.00';
            $customer->save();
        });

        audit::as_user(au_user::query()->find(8), static function () use ($customer): void {
            $customer->credit_limit = '9000.00';
            $customer->email        = 'financeiro@andrade.com.br';
            $customer->save();
        });

        $audits = $this->customer()->audits;

        $this->assertCount(2, $audits);
        $this->assertInstanceOf(audit::class, $audits[0]);
        $this->assertSame(['credit_limit' => ['antes' => '5000.00', 'depois' => '7500.00']], $audits[0]->changes());
        $this->assertEquals([
            'credit_limit' => ['antes' => '7500.00', 'depois' => '9000.00'],
            'email'        => ['antes' => 'contato@andrade.com.br', 'depois' => 'financeiro@andrade.com.br'],
        ], $audits[1]->changes());
        $this->assertSame('Marina Gerente', $audits[0]->user->name);
        $this->assertSame('Paulo Financeiro', $audits[1]->user->name);
        $this->assertSame('Comercial Andrade', $audits[1]->auditable->name, 'morph_to volta ao cliente');
    }

    public function test_eager_loading_audits_for_a_list(): void
    {
        $this->pdo->exec("INSERT INTO au_customers (id, name, credit_limit) VALUES (2, 'Padaria Sol', '100.00')");

        foreach ([1, 2] as $id) {
            $customer               = au_customer::query()->find($id);
            $customer->credit_limit = '200.00';
            $customer->save();
        }

        $this->pdo->reset_statements();
        $customers = au_customer::with('audits')->order_by('id')->get();

        $this->assertCount(1, $customers[0]->audits);
        $this->assertCount(1, $customers[1]->audits);
        $this->assertSame(2, $this->pdo->reset_statements(), 'clientes + auditorias numa consulta');
    }

    // ─── created / deleted / restored ───────────────────────────────────────

    public function test_create_records_new_values_without_key_timestamps_hidden_or_excluded(): void
    {
        $customer = new au_customer();
        $customer->force_fill([
            'name'         => 'Mercado Bom Preço',
            'email'        => 'compras@bompreco.com.br',
            'credit_limit' => '1200.00',
            'password'     => 'segredo',
            'last_seen'    => '2026-03-01',
        ]);
        $customer->save();

        $rows = $this->rows();
        $this->assertCount(1, $rows);
        $this->assertSame('created', $rows[0]['event']);
        $this->assertSame((string) $customer->id, (string) $rows[0]['auditable_id']);
        $this->assertNull($rows[0]['old_values']);
        $this->assertSame([
            'name'         => 'Mercado Bom Preço',
            'email'        => 'compras@bompreco.com.br',
            'credit_limit' => '1200.00',
        ], json_decode($rows[0]['new_values'], true));
    }

    public function test_hard_delete_records_the_old_values(): void
    {
        $customer = $this->customer();
        $customer->delete();

        $rows = $this->rows();
        $this->assertSame('deleted', $rows[0]['event']);
        $this->assertSame('1', (string) $rows[0]['auditable_id']);
        $this->assertNull($rows[0]['new_values']);

        $old = json_decode($rows[0]['old_values'], true);
        $this->assertSame('Comercial Andrade', $old['name']);
        $this->assertSame('5000.00', $old['credit_limit']);
        $this->assertSame('active', $old['status']);
        $this->assertArrayNotHasKey('password', $old);
        $this->assertArrayNotHasKey('last_seen', $old);
        $this->assertArrayNotHasKey('id', $old);
        $this->assertArrayNotHasKey('updated_at', $old);
    }

    public function test_soft_delete_restore_and_force_delete(): void
    {
        $order = new au_order();
        $order->force_fill(['code' => 'PED-1001', 'status' => 'open', 'total' => '350.00']);
        $order->save();

        $order->delete();
        $this->assertTrue($order->trashed());

        $trashed = au_order::only_deleted()->find($order->id);
        $trashed->restore();

        $trashed->force_delete();

        $events = array_column($this->rows(), 'event');
        $this->assertSame(['created', 'deleted', 'restored', 'deleted'], $events);

        $restored = $this->rows()[2];
        $this->assertArrayHasKey('deleted_at', json_decode($restored['old_values'], true));
        $this->assertSame(['deleted_at' => null], json_decode($restored['new_values'], true));
    }

    // ─── O que não vira linha ───────────────────────────────────────────────

    public function test_save_without_real_change_writes_nothing(): void
    {
        $customer = $this->customer();
        $customer->save();                          // só updated_at

        $customer->credit_limit = '5000';           // mesmo valor, outro formato
        $customer->save();

        $customer->credit_limit = 5000.0;
        $customer->save();

        $customer->last_seen = '2026-05-05';        // campo fora da trilha
        $customer->save();

        $customer->password = 'hash-novo';          // oculto
        $customer->save();

        $this->assertSame([], $this->rows());
        $this->assertSame('hash-novo', $this->pdo->query('SELECT password FROM au_customers WHERE id = 1')->fetchColumn(), 'o save gravou');
    }

    public function test_number_comparison_keeps_every_digit(): void
    {
        $this->pdo->exec("UPDATE au_customers SET credit_limit = '12345678901234567' WHERE id = 1");

        $customer               = $this->customer();
        $customer->credit_limit = '12345678901234568';
        $customer->save();

        $customer->credit_limit = '0012345678901234568.000';
        $customer->save();

        $rows = $this->rows();
        $this->assertCount(1, $rows, 'float acharia os dois iguais; o texto normalizado não');
        $this->assertSame(['credit_limit' => '12345678901234568'], json_decode($rows[0]['new_values'], true));
    }

    public function test_without_auditing_and_save_quietly_write_nothing(): void
    {
        $customer = $this->customer();

        $result = audit::without_auditing(static function () use ($customer): string {
            $customer->credit_limit = '1.00';
            $customer->save();

            // Aninhado: ao sair do de dentro, continua pausado.
            audit::without_auditing(static fn () => null);
            $customer->credit_limit = '2.00';
            $customer->save();

            return 'feito';
        });

        $this->assertSame('feito', $result);
        $this->assertFalse(audit::paused());

        $customer->credit_limit = '3.00';
        $customer->save_quietly();

        $this->assertSame([], $this->rows());

        $customer->credit_limit = '4.00';
        $customer->save();
        $this->assertCount(1, $this->rows(), 'depois da pausa volta a gravar');
        $this->assertSame(['credit_limit' => '3.00'], json_decode($this->rows()[0]['old_values'], true));
    }

    public function test_without_auditing_restores_after_an_exception(): void
    {
        try {
            audit::without_auditing(static function (): void {
                throw new \RuntimeException('falhou');
            });
        } catch (\RuntimeException) {
        }

        $this->assertFalse(audit::paused());
    }

    // ─── Valores especiais ──────────────────────────────────────────────────

    public function test_encrypted_enum_and_listener_changes(): void
    {
        au_customer::$touchNotes = 'revisado pelo financeiro';

        $customer           = $this->customer();
        $customer->document = '12.345.678/0001-95';
        $customer->status   = au_status::blocked;
        $customer->save();

        $rows = $this->rows();
        $old  = json_decode($rows[0]['old_values'], true);
        $new  = json_decode($rows[0]['new_values'], true);

        $this->assertSame(audit::ENCRYPTED, $new['document'], 'o valor cifrado não vai para a trilha');
        $this->assertNull($old['document']);
        $this->assertSame('active', $old['status']);
        $this->assertSame('blocked', $new['status'], 'enum vira o valor');
        $this->assertSame('revisado pelo financeiro', $new['notes'], 'o que um listener do app muda no updating também entra');
        $this->assertStringNotContainsString('12.345.678', (string) $rows[0]['new_values']);
    }

    public function test_morph_map_alias_is_used_for_the_type(): void
    {
        model::morph_map(['cliente' => au_customer::class, 'usuario' => au_user::class]);

        audit::as_user(au_user::query()->find(7), function (): void {
            $customer               = $this->customer();
            $customer->credit_limit = '6000.00';
            $customer->save();
        });

        $row = $this->rows()[0];
        $this->assertSame('cliente', $row['auditable_type']);
        $this->assertSame('usuario', $row['user_type']);
        $this->assertCount(1, $this->customer()->audits);
        $this->assertSame('Marina Gerente', $this->customer()->audits[0]->user->name);
    }

    // ─── Autor ──────────────────────────────────────────────────────────────

    public function test_author_resolution_order(): void
    {
        $this->assertNull(audit::current_user(), 'CLI sem nada: sem autor');

        audit::resolve_user_using(static fn () => au_user::query()->find(8));
        $this->assertSame('Paulo Financeiro', audit::current_user()->name);

        // as_user vence o resolver, inclusive com null (ação do sistema).
        audit::as_user(au_user::query()->find(7), function (): void {
            $this->assertSame('Marina Gerente', audit::current_user()->name);

            audit::as_user(null, function (): void {
                $this->assertNull(audit::current_user());
            });

            $this->assertSame('Marina Gerente', audit::current_user()->name);
        });

        $this->assertSame('Paulo Financeiro', audit::current_user()->name);

        audit::resolve_user_using(static fn () => 'não é objeto');
        $this->assertNull(audit::current_user());
    }

    public function test_object_user_that_is_not_a_model(): void
    {
        $robot = new class {
            public int $id = 99;
        };

        audit::as_user($robot, function (): void {
            $customer               = $this->customer();
            $customer->credit_limit = '1.00';
            $customer->save();
        });

        $row = $this->rows()[0];
        $this->assertSame(get_class($robot), $row['user_type']);
        $this->assertSame('99', (string) $row['user_id']);
    }

    // ─── Falha ao gravar ────────────────────────────────────────────────────

    public function test_audit_failure_is_not_swallowed_and_the_transaction_rolls_back(): void
    {
        $this->pdo->exec('DROP TABLE audits');

        $db = connection::get_instance();

        try {
            $db->transaction(function (): void {
                $customer               = $this->customer();
                $customer->credit_limit = '9999.00';
                $customer->save();
            });
            $this->fail('sem a tabela audits, o save não pode passar calado');
        } catch (\Throwable $e) {
            $this->assertStringContainsStringIgnoringCase('audits', $e->getMessage());
        }

        $this->assertSame('5000.00', $this->pdo->query('SELECT credit_limit FROM au_customers WHERE id = 1')->fetchColumn());
    }

    // ─── scrub e retenção das auditorias ─────────────────────────────────────

    public function test_scrub_replaces_values_of_the_record_only(): void
    {
        $this->pdo->exec("INSERT INTO au_customers (id, name, email, credit_limit) VALUES (2, 'Padaria Sol', 'sol@padaria.com.br', '100.00')");

        foreach ([1, 2] as $id) {
            $customer        = au_customer::query()->find($id);
            $customer->email = 'novo' . $id . '@empresa.com.br';
            $customer->name  = 'Nome ' . $id;
            $customer->save();
        }

        $changed = audit::scrub($this->customer(), ['email']);
        $this->assertSame(1, $changed);

        $rows = $this->rows();
        $this->assertEquals(['email' => audit::ANONYMIZED, 'name' => 'Comercial Andrade'], json_decode($rows[0]['old_values'], true));
        $this->assertEquals(['email' => audit::ANONYMIZED, 'name' => 'Nome 1'], json_decode($rows[0]['new_values'], true));
        $this->assertSame('sol@padaria.com.br', json_decode($rows[1]['old_values'], true)['email'], 'outro cliente fica igual');

        $this->assertSame(1, audit::scrub($this->customer()));
        $this->assertEquals(['email' => audit::ANONYMIZED, 'name' => audit::ANONYMIZED], json_decode($this->rows()[0]['new_values'], true));
        $this->assertSame(0, audit::scrub($this->customer()), 'nada mais a trocar');
    }

    public function test_audit_retention_comes_from_config(): void
    {
        $this->assertNull(audit::retention_days());
        $this->pdo->exec("INSERT INTO audits (auditable_type, auditable_id, event, created_at) VALUES
            ('x', '1', 'updated', '2025-01-01T00:00:00'), ('x', '1', 'updated', '2026-11-20T00:00:00')");

        $this->assertSame(0, audit::prune_all(), 'sem prazo, nada sai');

        config::set('system.audit', ['retention_days' => 365]);
        clock::freeze('2026-12-13 10:00:00');

        $this->assertSame(365, audit::retention_days());
        $this->assertSame(1, audit::prunable_count());
        $this->assertSame(1, audit::prune_all());
        $this->assertSame(['2026-11-20T00:00:00'], array_column($this->rows(), 'created_at'));

        config::set('system.audit', ['retention_days' => 0]);
        $this->assertNull(audit::retention_days(), '0 = guarda sempre');
    }

    public function test_audit_table_on_a_named_connection(): void
    {
        $other = new fake_pdo('mysql');
        self::create_tables($other);
        connection::swap_for_test($other, [], 'auditoria');

        config::set('system.audit', ['connection' => 'auditoria']);

        $customer               = $this->customer();
        $customer->credit_limit = '8000.00';
        $customer->save();

        $this->assertSame([], $this->rows(), 'nada no banco do app');
        $this->assertSame(1, (int) $other->query('SELECT COUNT(*) FROM audits')->fetchColumn());
        $this->assertCount(1, $this->customer()->audits, 'a leitura vai ao mesmo banco');
    }
}
