<?php

namespace MUCRM\Tests\audit;

use MUCRM\engine\audit\audit;
use MUCRM\engine\core\config;
use MUCRM\engine\database\connection;
use MUCRM\engine\eloquent\container;
use MUCRM\engine\eloquent\model;
use MUCRM\engine\privacy\privacy;
use MUCRM\engine\support\clock;
use MUCRM\Tests\audit\models\{au_access_log, au_customer, au_invoice, au_lead, au_order, au_status, au_user};
use MUCRM\Tests\support\fake_pdo;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/models/audit_models.php';

/**
 * LGPD (contrato personal_data, privacy::export e privacy::anonymize) e retenção
 * (trait prunable).
 */
class privacy_prune_test extends TestCase
{
    private fake_pdo $pdo;

    private const CPF = '111.444.777-35';

    /** Models com personal_data deste teste. */
    private const MODELS = [au_customer::class, au_invoice::class, au_lead::class];

    protected function setUp(): void
    {
        $this->pdo = new fake_pdo('mysql');
        container::set('db', connection::swap_for_test($this->pdo));

        model::flush_morph_map();
        model::flush_model_cache();
        audit::resolve_user_using(null);
        au_lead::$failWith      = null;
        au_access_log::$pruned  = [];
        au_access_log::$block   = false;
        au_customer::$touchNotes = null;

        config::set('system.app_key', 'chave-de-teste-auditoria-0123456789abcdef');
        config::set('system.audit', null);

        audit_trail_test::create_tables($this->pdo);

        $this->pdo->exec("INSERT INTO au_customers (id, name, email, cpf, credit_limit, status, created_at, updated_at) VALUES
            (1, 'Joana Ribeiro', 'joana@exemplo.com.br', '" . self::CPF . "', '5000.00', 'active', '2026-01-01T08:00:00', '2026-01-01T08:00:00'),
            (2, 'Carlos Lima', 'carlos@exemplo.com.br', '529.982.247-25', '800.00', 'active', '2026-01-01T08:00:00', '2026-01-01T08:00:00')");
        $this->pdo->exec("INSERT INTO au_invoices (id, number, customer_cpf, issued_at) VALUES
            (10, 'NF-1001', '" . self::CPF . "', '2025-03-10'), (11, 'NF-0042', '" . self::CPF . "', '2019-05-02'),
            (12, 'NF-1002', '529.982.247-25', '2025-04-01')");
        $this->pdo->exec("INSERT INTO au_leads (id, name, cpf, source) VALUES
            (20, 'Joana R.', '" . self::CPF . "', 'feira 2025'), (21, 'Outro', '000.000.001-91', 'site')");
    }

    protected function tearDown(): void
    {
        clock::unfreeze();
        connection::flush();
        model::flush_morph_map();
        config::set('system.audit', null);
    }

    /** @return list<array<string, mixed>> */
    private function audits(): array
    {
        return $this->pdo->query('SELECT * FROM audits ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
    }

    private function value(string $sql): mixed
    {
        return $this->pdo->query($sql)->fetchColumn();
    }

    // ─── Exportação (direito de acesso) ─────────────────────────────────────

    public function test_export_collects_the_subject_data_from_every_model(): void
    {
        clock::freeze('2026-12-13 10:30:00');

        $data = privacy::export(self::CPF, self::MODELS);

        $this->assertSame(self::CPF, $data['titular']);
        $this->assertSame('2026-12-13 10:30:00', $data['gerado_em']);
        $this->assertSame(['au_customer', 'au_invoice', 'au_lead'], array_keys($data['dados']));
        $this->assertSame([[
            'nome'     => 'Joana Ribeiro',
            'email'    => 'joana@exemplo.com.br',
            'cpf'      => self::CPF,
            'situacao' => 'active',
            'limite'   => '5000.00',
        ]], $data['dados']['au_customer'], 'enum sai como o valor');
        $this->assertCount(2, $data['dados']['au_invoice']);
        $this->assertSame([['nome' => 'Joana R.', 'origem' => 'feira 2025']], $data['dados']['au_lead']);

        $json = json_encode($data, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('Carlos', $json, 'nada de outro titular');
    }

    public function test_export_uses_the_morph_map_alias_and_skips_models_without_records(): void
    {
        model::morph_map(['cliente' => au_customer::class]);

        $data = privacy::export('529.982.247-25', self::MODELS);

        $this->assertSame(['cliente', 'au_invoice'], array_keys($data['dados']));
        $this->assertSame([], privacy::export('000.000.000-00', self::MODELS)['dados']);
    }

    public function test_export_rejects_a_class_without_the_contract(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        privacy::export(self::CPF, [au_order::class]);
    }

    // ─── Anonimização (direito de eliminação) ───────────────────────────────

    public function test_pretend_lists_and_changes_nothing(): void
    {
        $report = privacy::anonymize(self::CPF, true, self::MODELS);

        $this->assertSame([
            ['model' => 'au_customer', 'id' => '1', 'status' => 'pending', 'reason' => null],
            ['model' => 'au_invoice', 'id' => '10', 'status' => 'kept', 'reason' => 'nota fiscal: guarda de 5 anos (obrigação fiscal)'],
            ['model' => 'au_invoice', 'id' => '11', 'status' => 'pending', 'reason' => null],
            ['model' => 'au_lead', 'id' => '20', 'status' => 'pending', 'reason' => null],
        ], $report);

        $this->assertSame('Joana Ribeiro', $this->value('SELECT name FROM au_customers WHERE id = 1'));
        $this->assertSame(1, (int) $this->value('SELECT COUNT(*) FROM au_leads WHERE id = 20'));
        $this->assertSame([], $this->audits());
    }

    public function test_anonymize_changes_the_subject_keeps_what_the_law_requires_and_cleans_the_trail(): void
    {
        // Trilha anterior: o e-mail e o limite mudaram com a Joana identificada.
        audit::as_user(au_user::query()->find(7) ?? null, function (): void {
            $customer               = au_customer::query()->find(1);
            $customer->email        = 'joana.ribeiro@exemplo.com.br';
            $customer->credit_limit = '6500.00';
            $customer->save();
        });

        $report = privacy::anonymize(self::CPF, false, self::MODELS);

        $this->assertSame(['anonymized', 'kept', 'anonymized', 'anonymized'], array_column($report, 'status'));

        // Cliente: sem nome, e-mail e CPF; o limite (dado da empresa) fica.
        $row = $this->pdo->query('SELECT * FROM au_customers WHERE id = 1')->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('Titular anonimizado', $row['name']);
        $this->assertNull($row['email']);
        $this->assertNull($row['cpf']);
        $this->assertSame('6500.00', $row['credit_limit']);

        // Nota dentro do prazo fica com o CPF; a antiga perde.
        $this->assertSame(self::CPF, $this->value('SELECT customer_cpf FROM au_invoices WHERE id = 10'));
        $this->assertNull($this->value('SELECT customer_cpf FROM au_invoices WHERE id = 11') ?: null);

        // Lead: apagado.
        $this->assertSame(0, (int) $this->value('SELECT COUNT(*) FROM au_leads WHERE id = 20'));

        // Outro titular: intacto.
        $this->assertSame('Carlos Lima', $this->value('SELECT name FROM au_customers WHERE id = 2'));
        $this->assertSame(1, (int) $this->value('SELECT COUNT(*) FROM au_leads WHERE id = 21'));

        $audits = $this->audits();
        $this->assertSame(['updated', 'anonymized', 'anonymized', 'anonymized'], array_column($audits, 'event'));

        // A linha antiga perde o e-mail; o limite continua na trilha.
        $first = json_decode($audits[0]['old_values'], true);
        $this->assertSame(audit::ANONYMIZED, $first['email']);
        $this->assertSame('5000.00', $first['credit_limit']);
        $this->assertSame(audit::ANONYMIZED, json_decode($audits[0]['new_values'], true)['email']);

        // A linha "anonymized" não guarda o dado pessoal: só os valores novos.
        $this->assertNull($audits[1]['old_values']);
        $this->assertEquals(['name' => 'Titular anonimizado', 'email' => null, 'cpf' => null], json_decode($audits[1]['new_values'], true));

        foreach ($audits as $audit) {
            $text = $audit['old_values'] . $audit['new_values'];
            $this->assertStringNotContainsString('joana', strtolower($text));
            $this->assertStringNotContainsString(self::CPF, $text);
        }
    }

    public function test_anonymize_of_a_deleted_record_scrubs_its_whole_trail(): void
    {
        $lead       = au_lead::query()->find(20);
        $lead->name = 'Joana Ribeiro';
        $lead->save();

        privacy::anonymize(self::CPF, false, [au_lead::class]);

        $audits = $this->audits();
        $this->assertSame(['updated', 'anonymized'], array_column($audits, 'event'));
        $this->assertSame(['name' => audit::ANONYMIZED], json_decode($audits[0]['old_values'], true));
        $this->assertSame(['name' => audit::ANONYMIZED], json_decode($audits[0]['new_values'], true));
        $this->assertSame('20', (string) $audits[1]['auditable_id']);
        $this->assertNull($audits[1]['new_values']);
    }

    public function test_anonymize_runs_in_one_transaction(): void
    {
        au_lead::$failWith = 'erro no meio do pedido';

        try {
            privacy::anonymize(self::CPF, false, self::MODELS);
            $this->fail('o erro precisa subir');
        } catch (\RuntimeException $e) {
            $this->assertSame('erro no meio do pedido', $e->getMessage());
        }

        $this->assertSame('Joana Ribeiro', $this->value('SELECT name FROM au_customers WHERE id = 1'), 'o cliente voltou');
        $this->assertSame(self::CPF, $this->value('SELECT customer_cpf FROM au_invoices WHERE id = 11'));
        $this->assertSame([], $this->audits());
    }

    public function test_anonymize_without_records_returns_an_empty_report(): void
    {
        $this->assertSame([], privacy::anonymize('000.000.000-00', false, self::MODELS));
    }

    // ─── Retenção (prunable) ────────────────────────────────────────────────

    private function seed_logs(int $old, int $recent): void
    {
        for ($i = 0; $i < $old; $i++) {
            $this->pdo->exec("INSERT INTO au_access_logs (path, created_at) VALUES ('/clientes', '2026-01-0" . ($i % 9 + 1) . "')");
        }

        for ($i = 0; $i < $recent; $i++) {
            $this->pdo->exec("INSERT INTO au_access_logs (path, created_at) VALUES ('/pedidos', '2026-11-01')");
        }
    }

    public function test_prune_deletes_only_what_passed_the_deadline_in_chunks(): void
    {
        $this->seed_logs(7, 3);

        $this->assertSame(7, au_access_log::prunable_count());

        $this->pdo->reset_statements();
        $this->assertSame(7, au_access_log::prune_all(3));

        $this->assertSame(3, (int) $this->value('SELECT COUNT(*) FROM au_access_logs'));
        $this->assertSame(0, (int) $this->value("SELECT COUNT(*) FROM au_access_logs WHERE created_at < '2026-06-01'"));
        $this->assertCount(7, au_access_log::$pruned, 'pruning() roda para cada um');

        $selects = array_filter($this->pdo->statements, static fn (string $sql): bool => stripos(ltrim($sql), 'select') === 0);
        $this->assertCount(3, $selects, 'lotes de 3: 3 + 3 + 1');

        $this->assertSame(0, au_access_log::prune_all(), 'de novo: nada');
    }

    public function test_prune_stops_when_a_listener_cancels_the_delete(): void
    {
        $this->seed_logs(4, 0);
        au_access_log::$block = true;

        $this->assertSame(0, au_access_log::prune_all(2), 'não entra em laço infinito');
        $this->assertSame(4, (int) $this->value('SELECT COUNT(*) FROM au_access_logs'));
    }

    public function test_prune_with_soft_deletes_removes_the_rows_including_the_trash_and_audits(): void
    {
        $this->pdo->exec("INSERT INTO au_orders (id, code, status, total, created_at, updated_at, deleted_at) VALUES
            (1, 'PED-1', 'canceled', '10.00', '2025-10-01', '2025-10-01', NULL),
            (2, 'PED-2', 'canceled', '20.00', '2025-11-01', '2025-11-01', '2025-11-02'),
            (3, 'PED-3', 'canceled', '30.00', '2026-11-01', '2026-11-01', NULL),
            (4, 'PED-4', 'paid', '40.00', '2025-01-01', '2025-01-01', NULL)");

        $this->assertSame(2, au_order::prunable_count());
        $this->assertSame(2, au_order::prune_all());

        $this->assertSame([3, 4], array_map('intval', $this->pdo->query('SELECT id FROM au_orders ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN)));
        $this->assertSame(['deleted', 'deleted'], array_column($this->audits(), 'event'), 'o prune passa pelo delete(): a auditoria registra');
    }
}
