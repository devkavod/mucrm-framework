<?php

namespace MUCRM\Tests\audit;

use MUCRM\engine\audit\audit;
use MUCRM\engine\audit\auditable;
use MUCRM\engine\core\config;
use MUCRM\engine\database\connection;
use MUCRM\engine\eloquent\concerns\has_uuids;
use MUCRM\engine\eloquent\container;
use MUCRM\engine\eloquent\model;
use MUCRM\engine\privacy\personal_data;
use MUCRM\engine\privacy\privacy;
use MUCRM\engine\schema\blueprint;
use MUCRM\engine\schema\schema;
use MUCRM\engine\support\clock;
use MUCRM\Tests\support\live_database;
use MUCRM\Tests\support\temp_project;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Auditoria, LGPD e retenção num banco de verdade (MySQL e SQL Server), na tabela
 * que o publish:audits cria. Cada teste cria um banco mucrm_t_aud_* e apaga no fim.
 *
 * O SQL Server é o caso difícil: auditable_id é NVARCHAR e o id do cliente é INT;
 * com ids UUID de outro model na mesma coluna, a consulta não pode converter a
 * coluna para número.
 *
 * Também roda o CLI de verdade (MySQL): publish:audits, migrate, um comando do app
 * que muda o limite, privacy:export, privacy:anonymize, model:prune e o model:prune
 * agendado passando pela fila.
 */
class audit_live_test extends TestCase
{
    use live_database;

    private string $root = '';

    protected function tearDown(): void
    {
        clock::unfreeze();
        model::flush_morph_map();
        model::flush_model_cache();
        config::set('system.audit', null);

        $this->live_drop();

        if ($this->root !== '') {
            temp_project::remove($this->root);
        }
    }

    // ─── Em processo, nos dois bancos ───────────────────────────────────────

    #[DataProvider('live_drivers')]
    public function test_trail_on_the_published_table(string $driver): void
    {
        $this->connect($driver);
        $this->migrate();

        model::morph_map(['cliente' => live_aud_customer::class, 'contrato' => live_aud_contract::class]);

        // Linhas de outro model com chave UUID na mesma coluna auditable_id.
        $contract = new live_aud_contract();
        $contract->force_fill(['title' => 'Contrato de fornecimento 2026']);
        $contract->save();
        $contract->title = 'Contrato de fornecimento 2026 (aditivo)';
        $contract->save();

        $customer = new live_aud_customer();
        $customer->force_fill(['name' => 'Comercial Andrade', 'email' => 'contato@andrade.com.br', 'cpf' => '111.444.777-35', 'credit_limit' => '5000.00']);
        $customer->save();

        $manager = (object) ['id' => 7];

        audit::as_user($manager, static function () use ($customer): void {
            $customer->credit_limit = '7500.00';
            $customer->save();
        });

        // Mesmo valor vindo do banco como DECIMAL: nada novo na trilha.
        $loaded               = live_aud_customer::query()->find($customer->id);
        $loaded->credit_limit = '7500';
        $loaded->save();

        $audits = live_aud_customer::query()->find($customer->id)->audits;
        $this->assertCount(2, $audits, 'só as do cliente, sem converter as chaves UUID');
        $this->assertSame(['created', 'updated'], [$audits[0]->event, $audits[1]->event]);
        $this->assertSame(['credit_limit' => ['antes' => '5000.00', 'depois' => '7500.00']], $audits[1]->changes());
        $this->assertSame('7', $audits[1]->user_id);
        $this->assertSame('cliente', $audits[1]->auditable_type);
        $this->assertSame('Comercial Andrade', $audits[1]->auditable->name);

        $this->assertCount(2, live_aud_contract::query()->find($contract->id)->audits);

        $eager = live_aud_customer::with('audits')->get();
        $this->assertCount(2, $eager[0]->audits);

        // LGPD: o pedido do titular numa transação de verdade.
        $data = privacy::export('111.444.777-35', [live_aud_customer::class]);
        $this->assertSame('contato@andrade.com.br', $data['dados']['cliente'][0]['email']);

        $report = privacy::anonymize('111.444.777-35', false, [live_aud_customer::class]);
        $this->assertSame('anonymized', $report[0]['status']);

        $row = $this->pdo->query('SELECT name, email, cpf, credit_limit FROM live_aud_customers')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('Titular anonimizado', $row['name']);
        $this->assertNull($row['email']);
        $this->assertSame('7500.00', (string) $row['credit_limit']);

        $trail = (string) implode(' ', $this->pdo->query("SELECT CONCAT(COALESCE(old_values, ''), COALESCE(new_values, '')) FROM audits WHERE auditable_type = 'cliente'")->fetchAll(PDO::FETCH_COLUMN));
        $this->assertStringNotContainsString('andrade.com.br', $trail);
        $this->assertStringNotContainsString('111.444.777-35', $trail);
        $this->assertStringContainsString('7500.00', $trail, 'o limite (dado da empresa) fica na trilha');

        // Retenção das auditorias.
        config::set('system.audit', ['retention_days' => 30]);
        clock::freeze(date('Y-m-d H:i:s', strtotime('+40 days')));
        $this->assertSame(5, audit::prunable_count(), "cliente: created, updated, anonymized; contrato: created, updated");
        $this->assertSame(5, audit::prune_all(4));
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM audits')->fetchColumn());
    }

    #[DataProvider('live_drivers')]
    public function test_failed_audit_rolls_back_the_change(string $driver): void
    {
        $this->connect($driver);
        $this->migrate();

        $customer = new live_aud_customer();
        $customer->force_fill(['name' => 'Padaria Sol', 'credit_limit' => '100.00']);
        $customer->save();

        // Coluna event com 20 caracteres: um evento maior falha no banco (no MySQL,
        // com o modo estrito; sem ele o MySQL corta o texto calado).
        if ($driver === 'mysql') {
            $this->pdo->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES'");
        }

        $db     = connection::get_instance();
        $failed = null;

        try {
            $db->transaction(function () use ($customer): void {
                $customer->credit_limit = '900.00';
                $customer->save();

                audit::record($customer, str_repeat('x', 300), null, null);
            });
        } catch (\PDOException | \RuntimeException $e) {
            $failed = $e;
        }

        $this->assertNotNull($failed, 'o erro do banco precisa subir');

        $this->assertSame('100.00', (string) $this->pdo->query('SELECT credit_limit FROM live_aud_customers')->fetchColumn());
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM audits')->fetchColumn(), 'só o created');
    }

    // ─── CLI de verdade (MySQL) ─────────────────────────────────────────────

    public function test_cli_end_to_end_on_mysql(): void
    {
        $dsn = (string) getenv('MUCRM_TEST_MYSQL_DSN');

        if ($dsn === '' || !function_exists('proc_open')) {
            $this->markTestSkipped('Precisa de MUCRM_TEST_MYSQL_DSN e proc_open.');
        }

        $this->driver   = 'mysql';
        $this->liveAdmin = new PDO($dsn, getenv('MUCRM_TEST_MYSQL_USER') ?: null, getenv('MUCRM_TEST_MYSQL_PASS') ?: null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->database = 'mucrm_t_aud_' . bin2hex(random_bytes(4));
        $this->liveAdmin->exec("CREATE DATABASE `{$this->database}`");

        $this->root = temp_project::create('mucrm_audcli_', $this->cli_project($dsn) + temp_project::queue_migrations());

        [$code, $out] = temp_project::cli($this->root, ['publish:audits']);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('_create_audits_table.php', $out);

        [$code, $out, $err] = temp_project::cli($this->root, ['migrate', '--force']);
        $this->assertSame(0, $code, $out . $err);

        $db = new PDO(preg_replace('/dbname=[^;]+/', 'dbname=' . $this->database, $dsn), getenv('MUCRM_TEST_MYSQL_USER') ?: null, getenv('MUCRM_TEST_MYSQL_PASS') ?: null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec("INSERT INTO users (id, name) VALUES (7, 'Marina Gerente')");
        $db->exec("INSERT INTO customers (id, name, email, cpf, credit_limit) VALUES
            (1, 'Joana Ribeiro', 'joana@exemplo.com.br', '111.444.777-35', 5000.00),
            (2, 'Carlos Lima', 'carlos@exemplo.com.br', '529.982.247-25', 800.00)");
        $db->exec("INSERT INTO access_logs (path, created_at) VALUES
            ('/clientes', '2020-01-10 10:00:00'), ('/pedidos', '2020-02-10 10:00:00'), ('/faturas', NOW())");

        // O pronto da seção 17: limite com antes, depois e autor.
        [$code, $out, $err] = temp_project::cli($this->root, ['clientes:limite', '1', '7500.00', '--operador=7']);
        $this->assertSame(0, $code, $out . $err);

        $audit = $db->query("SELECT * FROM audits WHERE event = 'updated'")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('{"credit_limit":"5000.00"}', $audit['old_values']);
        $this->assertSame('{"credit_limit":"7500.00"}', $audit['new_values']);
        $this->assertSame('7', $audit['user_id']);
        $this->assertSame('MUCRM\\shared\\models\\user', $audit['user_type']);

        // Pedido do titular: o arquivo e a anonimização.
        [$code, $out, $err] = temp_project::cli($this->root, ['privacy:export', '111.444.777-35']);
        $this->assertSame(0, $code, $out . $err);
        $this->assertMatchesRegularExpression('/customer\s+1 registro/', $out);
        $files = glob($this->root . '/storage/app/privacy/titular_*.json');
        $this->assertCount(1, $files);
        $this->assertStringContainsString('joana@exemplo.com.br', (string) file_get_contents($files[0]));

        [$code, $out] = temp_project::cli($this->root, ['privacy:anonymize', '111.444.777-35']);
        $this->assertSame(0, $code, $out);
        $this->assertSame('Joana Ribeiro', $db->query('SELECT name FROM customers WHERE id = 1')->fetchColumn(), 'sem --force nada muda');

        [$code, $out, $err] = temp_project::cli($this->root, ['privacy:anonymize', '111.444.777-35', '--force']);
        $this->assertSame(0, $code, $out . $err);
        $this->assertStringContainsString('1 anonimizados, 0 mantidos.', $out);
        $this->assertSame('Titular anonimizado', $db->query('SELECT name FROM customers WHERE id = 1')->fetchColumn());
        $this->assertSame('Carlos Lima', $db->query('SELECT name FROM customers WHERE id = 2')->fetchColumn());
        $this->assertStringNotContainsString('joana', strtolower((string) implode(' ', $db->query('SELECT CONCAT(COALESCE(old_values, ""), COALESCE(new_values, "")) FROM audits')->fetchAll(PDO::FETCH_COLUMN))));

        // Retenção: só o que passou do prazo.
        [$code, $out] = temp_project::cli($this->root, ['model:prune', '--pretend']);
        $this->assertSame(0, $code, $out);
        $this->assertMatchesRegularExpression('/access_log\s+2 para apagar/', $out);

        [$code, $out] = temp_project::cli($this->root, ['model:prune']);
        $this->assertSame(0, $code, $out);
        $this->assertSame(['/faturas'], $db->query('SELECT path FROM access_logs')->fetchAll(PDO::FETCH_COLUMN));

        // Agendado: o cron:run põe na fila e o worker roda.
        $db->exec("INSERT INTO access_logs (path, created_at) VALUES ('/estoque', '2020-03-10 10:00:00')");

        [$code, $out, $err] = temp_project::cli($this->root, ['cron:run']);
        $this->assertSame(0, $code, $out . $err);
        $this->assertSame(1, (int) $db->query("SELECT COUNT(*) FROM queue_jobs WHERE payload LIKE '%model:prune%'")->fetchColumn());

        [$code, $out, $err] = temp_project::cli($this->root, ['jobs:run']);
        $this->assertSame(0, $code, $out . $err);
        $this->assertSame(['/faturas'], $db->query('SELECT path FROM access_logs')->fetchAll(PDO::FETCH_COLUMN));
        $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM queue_jobs')->fetchColumn());
        $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM queue_failed_jobs')->fetchColumn());
    }

    // ------------------------------------------------------------------

    private function connect(string $driver): void
    {
        $this->live_connect($driver, 'aud');
    }

    /** A migration do publish:audits e as tabelas do teste. */
    private function migrate(): void
    {
        $migration = require dirname(__DIR__, 2) . '/stubs/database/migrations/create_audits_table.php';
        $migration->up();

        schema::create('live_aud_customers', function (blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->nullable();
            $table->string('cpf', 20)->nullable();
            $table->decimal('credit_limit', 15, 2)->nullable();
            $table->timestamps();
        });

        schema::create('live_aud_contracts', function (blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('title');
            $table->timestamps();
        });
    }

    /** @return array<string, string> */
    private function cli_project(string $dsn): array
    {
        preg_match('/host=([^;]+)/', $dsn, $host);
        preg_match('/port=(\d+)/', $dsn, $port);

        return [
            '.env' => implode("\n", [
                'APP_KEY=chave-do-teste-de-auditoria-0123456789abcdef',
                'APP_ENV=local',
                'DB_HOST=' . ($host[1] ?? '127.0.0.1'),
                'DB_PORT=' . ($port[1] ?? '3306'),
                'DB_DATABASE=' . $this->database,
                'DB_USERNAME=' . (getenv('MUCRM_TEST_MYSQL_USER') ?: 'root'),
                'DB_PASSWORD=' . (getenv('MUCRM_TEST_MYSQL_PASS') ?: ''),
            ]) . "\n",
            'config/system.php' => <<<'PHP'
<?php

return [
    'theme'       => 'default',
    'stack'       => 'php',
    'app_key'     => env('APP_KEY', ''),
    'environment' => env('APP_ENV', 'production'),
    'debug'       => false,
    'timezone'    => 'America/Sao_Paulo',
    'log'         => ['driver' => 'file', 'level' => 'debug', 'format' => 'line'],
    'cache'       => ['default' => 'file'],
    'queue'       => ['default' => 'database'],
    'database'    => [
        'default' => 'mysql',
        'mysql'   => ['connection' => [
            'driver' => 'mysql', 'host' => env('DB_HOST'), 'port' => env('DB_PORT'),
            'database' => env('DB_DATABASE'), 'username' => env('DB_USERNAME'), 'password' => env('DB_PASSWORD'),
        ]],
    ],
    'audit' => ['retention_days' => null],
    'prune' => ['schedule' => '* * * * *'],
];
PHP,
            'database/migrations/2024_01_01_000001_create_users_table.php' => <<<'PHP'
<?php

use MUCRM\engine\database\migrations\migration;
use MUCRM\engine\schema\blueprint;
use MUCRM\engine\schema\schema;

return new class extends migration
{
    public function up(): void
    {
        schema::create('users', function (blueprint $table) {
            $table->id();
            $table->string('name');
        });

        schema::create('customers', function (blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->nullable();
            $table->string('cpf', 20)->nullable();
            $table->decimal('credit_limit', 15, 2)->nullable();
            $table->timestamps();
        });

        schema::create('access_logs', function (blueprint $table) {
            $table->id();
            $table->string('path');
            $table->date_time('created_at');
        });
    }

    public function down(): void
    {
        schema::drop_if_exists('access_logs');
        schema::drop_if_exists('customers');
        schema::drop_if_exists('users');
    }
};
PHP,
            'app/shared/models/user.php' => <<<'PHP'
<?php

namespace MUCRM\shared\models;

use MUCRM\engine\eloquent\model;

class user extends model
{
    protected string $table = 'users';
    protected bool $timestamps = false;
}
PHP,
            'app/shared/models/customer.php' => <<<'PHP'
<?php

namespace MUCRM\shared\models;

use MUCRM\engine\audit\auditable;
use MUCRM\engine\eloquent\model;
use MUCRM\engine\privacy\personal_data;

class customer extends model implements personal_data
{
    use auditable;

    protected string $table = 'customers';

    public static function of_subject(string $subject): iterable
    {
        return static::query()->where('cpf', $subject)->get();
    }

    public function export_personal_data(): array
    {
        return ['nome' => $this->name, 'email' => $this->email, 'cpf' => $this->cpf];
    }

    public function anonymize(): void
    {
        $this->name  = 'Titular anonimizado';
        $this->email = null;
        $this->cpf   = null;
        $this->save();
    }
}
PHP,
            'app/shared/models/access_log.php' => <<<'PHP'
<?php

namespace MUCRM\shared\models;

use MUCRM\engine\eloquent\builder;
use MUCRM\engine\eloquent\concerns\prunable;
use MUCRM\engine\eloquent\model;

class access_log extends model
{
    use prunable;

    protected string $table = 'access_logs';
    protected bool $timestamps = false;

    public function prunable(): builder
    {
        return static::query()->where('created_at', '<', date('Y-m-d H:i:s', strtotime('-180 days')));
    }
}
PHP,
            'app/console/commands/credit_limit_command.php' => <<<'PHP'
<?php

namespace MUCRM\console\commands;

use MUCRM\engine\audit\audit;
use MUCRM\engine\console\command;
use MUCRM\shared\models\customer;
use MUCRM\shared\models\user;

class credit_limit_command extends command
{
    protected string $name        = 'clientes:limite';
    protected string $description = 'Muda o limite de crédito de um cliente';
    protected array $arguments    = ['cliente' => 'Id do cliente', 'valor' => 'Novo limite'];
    protected array $options      = ['operador=' => 'Id do usuário que pediu'];

    public function handle(): int
    {
        $operator = user::query()->find($this->option('operador'));

        audit::as_user($operator, function (): void {
            $customer               = customer::query()->find($this->argument('cliente'));
            $customer->credit_limit = $this->argument('valor');
            $customer->save();
        });

        $this->line('Limite alterado.');

        return self::SUCCESS;
    }
}
PHP,
        ];
    }
}

class live_aud_customer extends model implements personal_data
{
    use auditable;

    protected string $table = 'live_aud_customers';

    public static function of_subject(string $subject): iterable
    {
        return static::query()->where('cpf', $subject)->get();
    }

    public function export_personal_data(): array
    {
        return ['nome' => $this->name, 'email' => $this->email];
    }

    public function anonymize(): void
    {
        $this->name  = 'Titular anonimizado';
        $this->email = null;
        $this->cpf   = null;
        $this->save();
    }
}

class live_aud_contract extends model
{
    use auditable;
    use has_uuids;

    protected string $table = 'live_aud_contracts';
}
