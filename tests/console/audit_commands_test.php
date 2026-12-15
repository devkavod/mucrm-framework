<?php

namespace MUCRM\Tests\console;

use MUCRM\engine\audit\audit;
use MUCRM\engine\cache\array_cache;
use MUCRM\engine\console\application;
use MUCRM\engine\console\command_registry;
use MUCRM\engine\console\model_prune_command;
use MUCRM\engine\console\output;
use MUCRM\engine\console\privacy_command;
use MUCRM\engine\console\publish_file_command;
use MUCRM\engine\console\run_command_job;
use MUCRM\engine\core\config;
use MUCRM\engine\database\connection;
use MUCRM\engine\eloquent\concerns\prunable;
use MUCRM\engine\eloquent\container;
use MUCRM\engine\eloquent\model_finder;
use MUCRM\engine\privacy\personal_data;
use MUCRM\engine\queue\scheduler;
use MUCRM\engine\queue\scheduler_lock;
use MUCRM\engine\support\clock;
use MUCRM\engine\testing\queue_fake;
use MUCRM\Tests\audit\audit_trail_test;
use MUCRM\Tests\support\fake_pdo;

require_once dirname(__DIR__) . '/audit/models/audit_models.php';

/**
 * Item 17: comandos model:prune, privacy:export, privacy:anonymize e publish:audits,
 * a descoberta dos models (model_finder) e o model:prune no agendador.
 *
 * Os models vão para app/ da raiz temporária com nomes diferentes em cada teste
 * (uma classe só pode ser declarada uma vez por processo).
 */
class audit_commands_test extends console_case
{
    private fake_pdo $pdo;

    protected function setUp(): void
    {
        parent::setUp();
        command_registry::flush();

        $this->pdo = new fake_pdo('mysql');
        container::set('db', connection::swap_for_test($this->pdo));
        audit_trail_test::create_tables($this->pdo);

        config::set('system.app_key', 'chave-de-teste-auditoria-0123456789abcdef');
        config::set('system.audit', null);
        config::set('system.prune', null);
    }

    protected function tearDown(): void
    {
        queue_fake::clear();
        command_registry::flush();
        clock::unfreeze();
        connection::flush();
        config::set('system.audit', null);
        config::set('system.prune', null);
        parent::tearDown();
    }

    /** Model de log com prunable em app/{pasta}/models. */
    private function prunable_model(string $class, string $folder = 'shared', string $table = 'au_access_logs'): void
    {
        $namespace = 'MUCRM\\' . str_replace('/', '\\', $folder) . '\\models';

        $this->put("app/{$folder}/models/{$class}.php", <<<PHP
<?php

namespace {$namespace};

use MUCRM\\engine\\eloquent\\builder;
use MUCRM\\engine\\eloquent\\concerns\\prunable;
use MUCRM\\engine\\eloquent\\model;

class {$class} extends model
{
    use prunable;

    protected string \$table = '{$table}';
    protected bool \$timestamps = false;

    public function prunable(): builder
    {
        return static::query()->where('created_at', '<', '2026-06-01');
    }
}
PHP);
    }

    /** Model de cliente com personal_data em app/shared/models. */
    private function personal_model(string $class): void
    {
        $this->put("app/shared/models/{$class}.php", <<<PHP
<?php

namespace MUCRM\\shared\\models;

use MUCRM\\engine\\audit\\auditable;
use MUCRM\\engine\\eloquent\\model;
use MUCRM\\engine\\privacy\\personal_data;

class {$class} extends model implements personal_data
{
    use auditable;

    protected string \$table = 'au_customers';

    public static function of_subject(string \$subject): iterable
    {
        return static::query()->where('email', \$subject)->get();
    }

    public function export_personal_data(): array
    {
        return ['nome' => \$this->name, 'email' => \$this->email];
    }

    public function anonymize(): void
    {
        \$this->name  = 'Titular anonimizado';
        \$this->email = null;
        \$this->save();
    }
}
PHP);
    }

    private function seed_logs(): void
    {
        $this->pdo->exec("INSERT INTO au_access_logs (path, created_at) VALUES
            ('/customers', '2026-01-10'), ('/orders', '2026-02-10'), ('/invoices', '2026-11-10')");
    }

    private function logs(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM au_access_logs')->fetchColumn();
    }

    // ─── model_finder ───────────────────────────────────────────────────────

    public function test_model_finder_finds_models_in_any_models_folder(): void
    {
        $this->prunable_model('mf_access_log');
        $this->prunable_model('mf_order_log', 'modules/vendas_mf');
        $this->personal_model('mf_customer');
        $this->put('app/http/admin/models/mf_admin_note.php', "<?php\n\nnamespace MUCRM\\http\\admin\\models;\n\nclass mf_admin_note extends \\MUCRM\\engine\\eloquent\\model\n{\n    protected string \$table = 'notes';\n}\n");
        $this->put('app/shared/models/mf_base.php', "<?php\n\nnamespace MUCRM\\shared\\models;\n\nabstract class mf_base extends \\MUCRM\\engine\\eloquent\\model\n{\n}\n");
        $this->put('app/shared/models/mf_not_a_model.php', "<?php\n\nnamespace MUCRM\\shared\\models;\n\nclass mf_not_a_model\n{\n}\n");
        $this->put('app/shared/services/mf_service_model.php', "<?php\n\nnamespace MUCRM\\shared\\services;\n\nclass mf_service_model extends \\MUCRM\\engine\\eloquent\\model\n{\n    protected string \$table = 'x';\n}\n");
        $this->put('app/shared/models/README.md', 'não é PHP');

        $all = model_finder::all();

        $this->assertContains('MUCRM\\shared\\models\\mf_access_log', $all);
        $this->assertContains('MUCRM\\modules\\vendas_mf\\models\\mf_order_log', $all);
        $this->assertContains('MUCRM\\shared\\models\\mf_customer', $all);
        $this->assertContains('MUCRM\\http\\admin\\models\\mf_admin_note', $all);
        $this->assertNotContains('MUCRM\\shared\\models\\mf_base', $all, 'abstrata');
        $this->assertNotContains('MUCRM\\shared\\models\\mf_not_a_model', $all, 'não é model');
        $this->assertNotContains('MUCRM\\shared\\services\\mf_service_model', $all, 'fora de uma pasta models');

        $using = model_finder::using(prunable::class);
        $this->assertContains('MUCRM\\shared\\models\\mf_access_log', $using);
        $this->assertContains('MUCRM\\modules\\vendas_mf\\models\\mf_order_log', $using);
        $this->assertNotContains('MUCRM\\shared\\models\\mf_customer', $using);

        $this->assertSame(['MUCRM\\shared\\models\\mf_customer'], array_values(array_filter(
            model_finder::implementing(personal_data::class),
            static fn (string $class): bool => str_starts_with($class, 'MUCRM\\shared\\models\\mf_')
        )));

        $this->assertSame([], model_finder::all(base_path('nao-existe')));
    }

    public function test_traits_of_follows_parents_and_nested_traits(): void
    {
        $traits = model_finder::traits_of(\MUCRM\Tests\audit\models\au_order::class);

        $this->assertContains(prunable::class, $traits);
        $this->assertContains(\MUCRM\engine\audit\auditable::class, $traits);
        $this->assertContains(\MUCRM\engine\eloquent\concerns\soft_deletes::class, $traits);
        $this->assertContains(\MUCRM\engine\eloquent\concerns\has_events::class, $traits, 'trait do model pai');
    }

    // ─── model:prune ────────────────────────────────────────────────────────

    public function test_model_prune_deletes_and_reports(): void
    {
        $this->prunable_model('mp_access_log');
        $this->seed_logs();

        [$code, $out] = $this->run_command(model_prune_command::class, 'model:prune', '--pretend');
        $this->assertSame(0, $code, $out);
        $this->assertMatchesRegularExpression('/mp_access_log\s+2 para apagar/', $out);
        $this->assertStringContainsString('nada foi apagado', $out);
        $this->assertSame(3, $this->logs());

        [$code, $out] = $this->run_command(model_prune_command::class, 'model:prune', '--chunk=1');
        $this->assertSame(0, $code, $out);
        $this->assertMatchesRegularExpression('/mp_access_log\s+2 apagados/', $out);
        $this->assertStringContainsString('Total: 2 apagados.', $out);
        $this->assertSame(1, $this->logs());
    }

    public function test_model_prune_filters_by_model_and_checks_options(): void
    {
        $this->prunable_model('mq_access_log');
        $this->prunable_model('mq_order_log', 'shared', 'au_orders');
        $this->seed_logs();

        [$code, $out] = $this->run_command(model_prune_command::class, 'model:prune', '--model=mq_access_log');
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('mq_access_log', $out);
        $this->assertStringNotContainsString('mq_order_log', $out);

        [$code, $out] = $this->run_command(model_prune_command::class, 'model:prune', '--model=MUCRM\\shared\\models\\mq_order_log', '--pretend');
        $this->assertSame(0, $code, $out);
        $this->assertMatchesRegularExpression('/mq_order_log\s+0 para apagar/', $out);

        [$code, $out] = $this->run_command(model_prune_command::class, 'model:prune', '--model=cliente');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('model sem prunable: cliente', $out);

        foreach (['--chunk=0', '--chunk=abc', '--force', 'extra'] as $bad) {
            [$code, $out] = $this->run_command(model_prune_command::class, 'model:prune', $bad);
            $this->assertSame(1, $code, $bad);
            $this->assertStringContainsString('Uso: php mucrm model:prune', $out);
        }
    }

    public function test_model_prune_without_models_and_with_audit_retention(): void
    {
        [$code, $out] = $this->run_command(model_prune_command::class, 'model:prune');
        $this->assertSame(0, $code);
        $this->assertSame('Nenhum model com prunable.', $out);

        config::set('system.audit', ['retention_days' => 30]);
        clock::freeze('2026-12-13 09:00:00');
        $this->pdo->exec("INSERT INTO audits (auditable_type, auditable_id, event, created_at) VALUES
            ('cliente', '1', 'updated', '2026-10-01T00:00:00'), ('cliente', '1', 'updated', '2026-12-01T00:00:00')");

        [$code, $out] = $this->run_command(model_prune_command::class, 'model:prune', '--model=audit');
        $this->assertSame(0, $code, $out);
        $this->assertMatchesRegularExpression('/audit\s+1 apagados/', $out);
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM audits')->fetchColumn());
    }

    // ─── privacy:export / privacy:anonymize ─────────────────────────────────

    public function test_privacy_export_writes_the_file_without_the_subject_in_the_name(): void
    {
        $this->personal_model('pe_customer');
        $this->pdo->exec("INSERT INTO au_customers (id, name, email) VALUES (1, 'Joana Ribeiro', 'joana@exemplo.com.br'), (2, 'Carlos', 'carlos@exemplo.com.br')");
        clock::freeze('2026-12-13 14:05:09');

        [$code, $out] = $this->run_command(privacy_command::class, 'privacy:export', 'joana@exemplo.com.br');
        $this->assertSame(0, $code, $out);
        $this->assertMatchesRegularExpression('/pe_customer\s+1 registro/', $out);

        $relative = 'storage/app/privacy/titular_' . substr(hash('sha256', 'joana@exemplo.com.br'), 0, 12) . '_20261213_140509.json';
        $this->assertStringContainsString('Arquivo: ' . base_path($relative), $out);

        $data = json_decode($this->read($relative), true);
        $this->assertSame('joana@exemplo.com.br', $data['titular']);
        $this->assertSame('2026-12-13 14:05:09', $data['gerado_em']);
        $this->assertSame(['pe_customer' => [['nome' => 'Joana Ribeiro', 'email' => 'joana@exemplo.com.br']]], array_intersect_key($data['dados'], ['pe_customer' => true]));
        $this->assertStringNotContainsString('joana', basename($relative));

        // --output e titular sem dados.
        [$code, $out] = $this->run_command(privacy_command::class, 'privacy:export', 'carlos@exemplo.com.br', '--output=' . base_path('storage/lgpd/carlos.json'));
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Carlos', $this->read('storage/lgpd/carlos.json'));

        [$code, $out] = $this->run_command(privacy_command::class, 'privacy:export', 'ninguem@exemplo.com.br');
        $this->assertSame(0, $code);
        $this->assertSame('Nenhum dado encontrado para o titular.', $out);
    }

    public function test_privacy_anonymize_needs_force(): void
    {
        $this->personal_model('pa_customer');
        $this->pdo->exec("INSERT INTO au_customers (id, name, email) VALUES (5, 'Joana Ribeiro', 'joana@exemplo.com.br')");

        [$code, $out] = $this->run_command(privacy_command::class, 'privacy:anonymize', 'joana@exemplo.com.br');
        $this->assertSame(0, $code, $out);
        $this->assertMatchesRegularExpression('/pa_customer #5\s+será anonimizado/', $out);
        $this->assertStringContainsString('Nada foi alterado: rode de novo com --force.', $out);
        $this->assertSame('Joana Ribeiro', $this->pdo->query('SELECT name FROM au_customers WHERE id = 5')->fetchColumn());

        [$code, $out] = $this->run_command(privacy_command::class, 'privacy:anonymize', 'joana@exemplo.com.br', '--force');
        $this->assertSame(0, $code, $out);
        $this->assertMatchesRegularExpression('/pa_customer #5\s+anonimizado/', $out);
        $this->assertStringContainsString('1 anonimizados, 0 mantidos.', $out);
        $this->assertSame('Titular anonimizado', $this->pdo->query('SELECT name FROM au_customers WHERE id = 5')->fetchColumn());
        $this->assertSame('anonymized', $this->pdo->query('SELECT event FROM audits')->fetchColumn());

        [$code, $out] = $this->run_command(privacy_command::class, 'privacy:anonymize', 'joana@exemplo.com.br', '--force');
        $this->assertSame('Nenhum dado encontrado para o titular.', $out, 'de novo: o titular não existe mais');
    }

    public function test_privacy_commands_check_the_arguments(): void
    {
        [$code, $out] = $this->run_command(privacy_command::class, 'privacy:export');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('informe o titular', $out);
        $this->assertStringContainsString('Uso: php mucrm privacy:export {titular} [--output=arquivo.json]', $out);

        [$code, $out] = $this->run_command(privacy_command::class, 'privacy:anonymize', 'a@b.com', 'c@d.com');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('argumento inesperado: c@d.com', $out);

        [$code, $out] = $this->run_command(privacy_command::class, 'privacy:export', 'a@b.com', '--force');
        $this->assertSame(1, $code, '--force é só do anonymize');

        [$code, $out] = $this->run_command(privacy_command::class, 'privacy:anonymize', 'a@b.com', '--output=x.json');
        $this->assertSame(1, $code, '--output é só do export');
    }

    public function test_privacy_without_models_is_an_error(): void
    {
        $finder = array_filter(
            model_finder::implementing(personal_data::class),
            static fn (string $class): bool => is_file(base_path('app/shared/models/' . basename(str_replace('\\', '/', $class)) . '.php'))
        );
        $this->assertSame([], array_values($finder), 'nenhum model com personal_data no app deste teste');

        [$code, $out] = $this->run_command(privacy_command::class, 'privacy:export', 'joana@exemplo.com.br');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('nenhum model implementa personal_data', $out);
    }

    // ─── publish:audits ─────────────────────────────────────────────────────

    public function test_publish_audits_creates_the_migration_once(): void
    {
        [$code, $out] = $this->run_command(publish_file_command::class, 'publish:audits');
        $this->assertSame(0, $code, $out);
        $this->assertMatchesRegularExpression('#criado   database/migrations/\d{4}_\d{2}_\d{2}_\d{6}_create_audits_table\.php#', $out);
        $this->assertStringContainsString('php mucrm migrate', $out);

        $files = glob(base_path('database/migrations') . '/*_create_audits_table.php');
        $this->assertCount(1, $files);

        $contents = (string) file_get_contents($files[0]);
        $this->assertStringContainsString("schema::create_if_not_exists('audits'", $contents);
        $this->assertStringNotContainsString("\r\n", $contents);

        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($files[0]) . ' 2>&1', $lines, $lint);
        $this->assertSame(0, $lint, implode("\n", $lines));

        [$code, $out] = $this->run_command(publish_file_command::class, 'publish:audits');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('o projeto já tem a migration: database/migrations/' . basename($files[0]), $out);
        $this->assertCount(1, glob(base_path('database/migrations') . '/*_create_audits_table.php'));
    }

    // ─── application e agendador ────────────────────────────────────────────

    public function test_application_knows_the_new_commands(): void
    {
        $app = new application();

        foreach (['model:prune', 'privacy:export', 'privacy:anonymize', 'publish:audits'] as $name) {
            $this->assertTrue($app->has($name), $name);
        }

        $this->assertFalse($app->requires_boot('publish:audits'), 'só grava um arquivo');
        $this->assertTrue($app->requires_boot('model:prune'));
        $this->assertTrue($app->requires_boot('privacy:anonymize'));

        $this->assertTrue($app->is_schedulable('model:prune'));
        $this->assertFalse($app->is_schedulable('privacy:anonymize'), 'apagar dados de alguém nunca é agendado');
        $this->assertFalse($app->is_schedulable('migrate:fresh'));

        $out = output::buffer();
        $app->run(['mucrm'], $out);
        $help = implode("\n", array_column($out->lines(), 'text'));

        $this->assertStringContainsString('Auditoria, LGPD e retenção', $help);
        $this->assertStringContainsString('model:prune [--model=] [--pretend] [--chunk=1000]', $help);
        $this->assertStringContainsString('privacy:anonymize {titular} [--force]', $help);
    }

    public function test_scheduler_queues_model_prune_only_when_there_is_something_to_prune(): void
    {
        queue_fake::fake();
        config::set('system.prune', ['schedule' => '* * * * *']);

        $pushed = static fn (): array => array_values(array_filter(
            queue_fake::pushed(),
            static fn (array $entry): bool => $entry['job'] instanceof run_command_job && ($entry['job']->payload()['command'] ?? '') === 'model:prune'
        ));

        (new scheduler(new scheduler_lock(new array_cache('teste_prune_1'))))->run();
        $this->assertSame([], $pushed(), 'sem model com prunable: nada');

        $this->prunable_model('ms_access_log');

        $scheduler = new scheduler(new scheduler_lock(new array_cache('teste_prune_2')));
        $scheduler->run();
        $this->assertCount(1, $pushed());
        $this->assertSame(['command' => 'model:prune', 'arguments' => []], $pushed()[0]['job']->payload());

        $scheduler->run();
        $this->assertCount(1, $pushed(), 'a trava não repete no mesmo minuto');

        config::set('system.prune', ['schedule' => null]);
        (new scheduler(new scheduler_lock(new array_cache('teste_prune_3'))))->run();
        $this->assertCount(1, $pushed(), 'schedule null desliga');

        config::set('system.prune', ['schedule' => '']);
        (new scheduler(new scheduler_lock(new array_cache('teste_prune_4'))))->run();
        $this->assertCount(1, $pushed(), "schedule '' desliga");
    }

    public function test_scheduler_default_is_three_in_the_morning(): void
    {
        queue_fake::fake();
        $this->prunable_model('mt_access_log');

        $count = static fn (): int => count(array_filter(
            queue_fake::pushed(),
            static fn (array $entry): bool => $entry['job'] instanceof run_command_job && ($entry['job']->payload()['command'] ?? '') === 'model:prune'
        ));

        clock::freeze('2026-12-13 02:59:00');
        (new scheduler(new scheduler_lock(new array_cache('teste_prune_5'))))->run();
        $this->assertSame(0, $count());

        clock::freeze('2026-12-13 03:00:00');
        (new scheduler(new scheduler_lock(new array_cache('teste_prune_6'))))->run();
        $this->assertSame(1, $count());
        $this->assertSame('0 3 * * *', scheduler::PRUNE_SCHEDULE);
    }

    public function test_queued_model_prune_runs_in_the_worker(): void
    {
        $this->prunable_model('mw_access_log');
        $this->seed_logs();

        (new run_command_job(['command' => 'model:prune', 'arguments' => []]))->handle();

        $this->assertSame(1, $this->logs());
    }
}
