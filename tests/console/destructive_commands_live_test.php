<?php

namespace MUCRM\Tests\console;

use MUCRM\Tests\support\temp_project;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Nenhum comando que altera ou apaga dados faz isso por engano: com --help, opção que não
 * existe ou argumento inválido, o banco e os arquivos do projeto ficam como estavam.
 *
 * Precisa de MUCRM_TEST_MYSQL_DSN; o teste cria e apaga o próprio banco.
 */
class destructive_commands_live_test extends TestCase
{
    private string $root = '';

    private string $database = '';

    private ?PDO $admin = null;

    protected function tearDown(): void
    {
        if ($this->admin !== null && $this->database !== '') {
            $this->admin->exec('DROP DATABASE IF EXISTS `' . $this->database . '`');
        }

        temp_project::remove($this->root);
    }

    public function test_mistakes_never_change_the_database(): void
    {
        $this->project();

        [$code, $out, $err] = temp_project::cli($this->root, ['migrate', '--seed']);
        $this->assertSame(0, $code, $out . $err);

        $db = $this->db();
        $db->exec("INSERT INTO queue_failed_jobs (queue, payload, exception, failed_at) VALUES ('default', 'x', 'erro', '2020-01-01 00:00:00')");
        $db->exec("INSERT INTO queue_jobs (queue, payload, available_at) VALUES ('default', 'x', '2020-01-01 00:00:00')");

        $before = $this->snapshot();
        $this->assertSame(['ana@empresa.com.br'], $db->query('SELECT email FROM customers')->fetchAll(PDO::FETCH_COLUMN));

        // Uma migration a mais, para o migrate também ter o que fazer.
        temp_project::write($this->root, 'database/migrations/2024_02_01_000000_create_extras_table.php', $this->migration('extras'));

        $commands = [
            'migrate'           => ['--fource', '--step=1', '--path=nao/existe', 'agora'],
            'migrate:rollback'  => ['--fource', '--step=abc', '--step=0', '--step=-1', '--seed', '3'],
            'migrate:reset'     => ['--fource', '--seed', '--step=1'],
            'migrate:refresh'   => ['--fource', '--sed', '--step=1'],
            'migrate:fresh'     => ['--fource', '--sed', '--pretned', '--path=nao/existe'],
            'db:seed'           => ['--clas=database_seeder', '--class=', 'database_seeder'],
            'jobs:run'          => ['--quue=default', 'default'],
            'jobs:work'         => ['--quue=default', '--max-jobs=abc', '--stop-when-emtpy'],
            'jobs:retry'        => ['--all', '--force'],
            'jobs:forget'       => ['--all', 'all', '--force'],
            'jobs:flush'        => ['--odler=7d', '--older=', '--older=ontem', '7d'],
            'cron:run'          => ['--fource', 'agora'],
            'model:prune'       => ['--modle=customer', '--chunk=abc', '--chunk=0', '--model=nao_existe'],
            'privacy:anonymize' => ['--fource', 'ana@empresa.com.br --fource'],
        ];

        foreach ($commands as $command => $mistakes) {
            foreach (['--help', '-h'] as $help) {
                // Com --force junto: a ajuda continua ganhando.
                foreach ([[$help], ['--force', $help]] as $args) {
                    [$code, $out] = temp_project::cli($this->root, [$command, ...$args]);
                    $this->assertSame(0, $code, $command);
                    $this->assertStringContainsString("  {$command}", $out);
                    $this->assertSame($before, $this->snapshot(), $command . ' ' . implode(' ', $args));
                }
            }

            foreach ($mistakes as $mistake) {
                [$code, , $err] = temp_project::cli($this->root, [$command, ...explode(' ', $mistake)]);
                $this->assertSame(1, $code, "{$command} {$mistake}");
                $this->assertNotSame('', $err, "{$command} {$mistake}");
                $this->assertSame($before, $this->snapshot(), "{$command} {$mistake}");
            }
        }

        // --pretend mostra o SQL e não muda nada.
        foreach (['migrate', 'migrate:rollback', 'migrate:reset', 'migrate:refresh', 'migrate:fresh'] as $command) {
            [$code, $out, $err] = temp_project::cli($this->root, [$command, '--pretend']);
            $this->assertSame(0, $code, $command . ': ' . $out . $err);
            $this->assertSame($before, $this->snapshot(), $command . ' --pretend');
        }

        // Pedido de verdade: funciona.
        [$code, $out, $err] = temp_project::cli($this->root, ['jobs:flush', '--older=7d']);
        $this->assertSame(0, $code, $out . $err);
        $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM queue_failed_jobs')->fetchColumn());

        [$code, $out, $err] = temp_project::cli($this->root, ['migrate:fresh', '--seed']);
        $this->assertSame(0, $code, $out . $err);
        $this->assertSame(['ana@empresa.com.br'], $this->db()->query('SELECT email FROM customers')->fetchAll(PDO::FETCH_COLUMN));
        $this->assertArrayHasKey('extras', $this->snapshot());
    }

    /** @return array<string, list<array<string, mixed>>> todas as linhas de cada tabela */
    private function snapshot(): array
    {
        $db   = $this->db();
        $data = [];

        foreach ($db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
            $data[$table] = $db->query("SELECT * FROM `{$table}`")->fetchAll(PDO::FETCH_ASSOC);
        }

        ksort($data);

        return $data;
    }

    private function db(): PDO
    {
        $dsn = (string) preg_replace('/dbname=[^;]+/', 'dbname=' . $this->database, (string) getenv('MUCRM_TEST_MYSQL_DSN'));

        return new PDO($dsn, getenv('MUCRM_TEST_MYSQL_USER') ?: null, getenv('MUCRM_TEST_MYSQL_PASS') ?: null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    private function migration(string $table): string
    {
        return <<<PHP
<?php

use MUCRM\\engine\\database\\migrations\\migration;
use MUCRM\\engine\\schema\\blueprint;
use MUCRM\\engine\\schema\\schema;

return new class extends migration
{
    public function up(): void
    {
        schema::create('{$table}', function (blueprint \$table) {
            \$table->id();
            \$table->string('email');
            \$table->timestamps();
        });
    }

    public function down(): void
    {
        schema::drop_if_exists('{$table}');
    }
};
PHP;
    }

    private function project(): void
    {
        $dsn = (string) getenv('MUCRM_TEST_MYSQL_DSN');

        if ($dsn === '') {
            $this->markTestSkipped('Precisa de MUCRM_TEST_MYSQL_DSN.');
        }

        preg_match('/host=([^;]+)/', $dsn, $host);
        preg_match('/port=(\d+)/', $dsn, $port);

        $this->admin    = new PDO($dsn, getenv('MUCRM_TEST_MYSQL_USER') ?: null, getenv('MUCRM_TEST_MYSQL_PASS') ?: null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->database = 'mucrm_t_destr_' . bin2hex(random_bytes(4));
        $this->admin->exec('CREATE DATABASE `' . $this->database . '`');

        $config = var_export([
            'theme'       => 'default',
            'stack'       => 'php',
            'app_key'     => 'chave-do-teste-dos-destrutivos-0123456789',
            'environment' => 'local',
            'debug'       => false,
            'timezone'    => 'America/Sao_Paulo',
            'log'         => ['driver' => 'file', 'level' => 'debug', 'format' => 'line'],
            'cache'       => ['default' => 'file'],
            'queue'       => ['default' => 'database'],
            'database'    => ['default' => 'mysql', 'mysql' => ['connection' => [
                'driver'   => 'mysql',
                'host'     => $host[1] ?? '127.0.0.1',
                'port'     => $port[1] ?? '3306',
                'database' => $this->database,
                'username' => (string) (getenv('MUCRM_TEST_MYSQL_USER') ?: 'root'),
                'password' => (string) (getenv('MUCRM_TEST_MYSQL_PASS') ?: ''),
            ]]],
        ], true);

        $this->root = temp_project::create('mucrm_destr_', [
            'config/system.php' => "<?php\n\nreturn {$config};\n",
            'database/migrations/2024_01_01_000000_create_customers_table.php' => $this->migration('customers'),
            // Model que os dois comandos de limpeza achariam: apagaria e anonimizaria a cliente.
            'app/shared/models/customer.php' => <<<'PHP'
<?php

namespace MUCRM\shared\models;

use MUCRM\engine\database\schema;
use MUCRM\engine\eloquent\builder;
use MUCRM\engine\eloquent\concerns\prunable;

class customer extends schema
{
    use prunable;

    protected string $table = 'customers';

    protected $fillable = ['email'];

    public function prunable(): builder
    {
        return self::where('id', '>', 0);
    }
}
PHP,
            'database/seeders/database_seeder.php' => <<<'PHP'
<?php

namespace MUCRM\database\seeders;

use MUCRM\engine\database\seeders\seeder;
use MUCRM\shared\models\customer;

class database_seeder extends seeder
{
    public function run(): void
    {
        customer::create(['email' => 'ana@empresa.com.br']);
    }
}
PHP,
        ] + temp_project::queue_migrations());
    }
}
