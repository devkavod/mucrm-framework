<?php

namespace MUCRM\Tests\database;

use MUCRM\engine\console\make_auth_stubs;
use MUCRM\engine\core\config;
use MUCRM\engine\database\migrations\migrator;
use MUCRM\engine\queue\database_queue;
use MUCRM\engine\queue\queue;
use MUCRM\engine\schema\schema;
use MUCRM\shared\jobs\worker_fixture\recorded_job;
use MUCRM\Tests\support\live_database;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../queue/fixtures/worker_jobs.php';

/**
 * As migrations que um projeto de verdade roda, nos três bancos: as do skeleton
 * (users, filas, api_tokens; cópia em fixtures/project_migrations), as do make:auth
 * e as do publish:audits e publish:roles.
 *
 * Sobe tudo, usa as tabelas como o framework usa (fila com e sem job único, e-mail
 * único, JSON), desfaz tudo e sobe de novo.
 *
 * Precisa de MUCRM_TEST_{MYSQL,PGSQL,SQLSRV}_DSN; cada teste cria e apaga o próprio banco.
 */
class project_migrations_live_test extends TestCase
{
    use live_database;

    private const TABLES = [
        'users', 'queue_jobs', 'queue_failed_jobs', 'api_tokens', 'password_reset_tokens',
        'audits', 'roles', 'permission_role', 'role_user', 'remember_tokens',
    ];

    private string $folder = '';

    private mixed $appKey = null;

    protected function tearDown(): void
    {
        queue::set_driver(null);
        $this->live_drop();

        if ($this->appKey !== null) {
            config::set('system.app_key', $this->appKey ?: null);
        }

        if ($this->folder !== '') {
            array_map('unlink', glob($this->folder . '/*.php') ?: []);
            @rmdir($this->folder);
        }

        parent::tearDown();
    }

    #[DataProvider('live_drivers')]
    public function test_project_migrations_up_use_down_and_up_again(string $driver): void
    {
        $this->live_connect($driver, 'mig');

        $migrator = new migrator($this->migrations_folder());
        $ran      = $migrator->run();

        $this->assertCount(9, $ran, implode("\n", $migrator->notes()));

        foreach (self::TABLES as $table) {
            $this->assertTrue(schema::has_table($table), "Tabela {$table} não foi criada no {$driver}.");
        }

        $this->assertTrue(schema::has_column('users', 'email_verified_at'));

        $this->use_the_tables();

        // Desfaz tudo: nenhuma tabela do projeto pode sobrar.
        $migrator->reset();

        foreach (self::TABLES as $table) {
            $this->assertFalse(schema::has_table($table), "Tabela {$table} sobrou depois do reset no {$driver}.");
        }

        // E sobe de novo do zero (deploy novo num banco limpo).
        $this->assertCount(9, $migrator->run());
        $this->assertSame([], $migrator->pending());
    }

    /**
     * Usa as tabelas recém-criadas do jeito que o framework e a aplicação usam.
     */
    private function use_the_tables(): void
    {
        // Fila: vários jobs comuns (signature NULL) e um único. No SQL Server o índice
        // único de coluna nullable precisa ser filtrado, senão o segundo NULL quebra.
        $this->appKey = config('system.app_key') ?? '';

        if (!$this->appKey) {
            config::set('system.app_key', 'test-key-project-migrations');
        }

        queue::set_driver(new database_queue());

        foreach (['boleto-1', 'boleto-2', 'boleto-3'] as $name) {
            $this->assertTrue(queue::push(new recorded_job(['name' => $name])));
        }

        $unique         = new recorded_job(['name' => 'fechamento']);
        $unique->unique = true;
        $again          = new recorded_job(['name' => 'fechamento']);
        $again->unique  = true;

        $this->assertTrue(queue::push($unique));
        $this->assertFalse(queue::push($again), 'O job único entrou duas vezes.');

        $row = queue::driver()->reserve('default');
        $this->assertNotNull($row);
        queue::driver()->delete($row);
        $this->assertSame(3, (int) $this->pdo->query('SELECT COUNT(*) FROM queue_jobs')->fetchColumn());

        // users: e-mail único.
        $now  = date('Y-m-d H:i:s');
        $user = $this->pdo->prepare('INSERT INTO users (email, name, password, created_at, updated_at) VALUES (?, ?, ?, ?, ?)');
        $user->execute(['ana@empresa.com.br', 'Ana', 'hash', $now, $now]);

        try {
            $user->execute(['ana@empresa.com.br', 'Outra Ana', 'hash', $now, $now]);
            $this->fail('O banco aceitou dois usuários com o mesmo e-mail.');
        } catch (PDOException) {
            // esperado
        }

        // api_tokens: JSON das permissões volta igual.
        $token = $this->pdo->prepare('INSERT INTO api_tokens (tokenable_type, tokenable_id, name, token, abilities) VALUES (?, ?, ?, ?, ?)');
        $token->execute(['user', '1', 'ERP', hash('sha256', 'segredo'), json_encode(['pedidos:ler', 'notas:emitir'])]);

        $abilities = $this->pdo->query('SELECT abilities FROM api_tokens')->fetchColumn();
        $this->assertSame(['pedidos:ler', 'notas:emitir'], json_decode((string) $abilities, true));

        // role_user: o mesmo papel duas vezes para o mesmo usuário é recusado.
        $this->pdo->exec("INSERT INTO roles (name, created_at, updated_at) VALUES ('financeiro', '{$now}', '{$now}')");
        $link = $this->pdo->prepare('INSERT INTO role_user (role_id, user_type, user_id) VALUES (1, ?, ?)');
        $link->execute(['user', '1']);

        try {
            $link->execute(['user', '1']);
            $this->fail('O banco aceitou o mesmo papel duas vezes para o usuário.');
        } catch (PDOException) {
            // esperado
        }
    }

    /**
     * Pasta temporária com as migrations na ordem em que um projeto as teria.
     */
    private function migrations_folder(): string
    {
        $this->folder = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mucrm_mig_' . bin2hex(random_bytes(4));
        mkdir($this->folder);

        foreach (glob(__DIR__ . '/fixtures/project_migrations/*.php') ?: [] as $file) {
            copy($file, $this->folder . '/' . basename($file));
        }

        $stubs = dirname(__DIR__, 2) . '/stubs/database/migrations';

        $files = [
            '2024_02_01_000001_create_password_reset_tokens_table.php'   => make_auth_stubs::password_tokens_migration(),
            '2024_02_01_000002_add_email_verified_at_to_users_table.php' => make_auth_stubs::email_verified_migration(),
            '2024_03_01_000001_create_audits_table.php'                  => (string) file_get_contents($stubs . '/create_audits_table.php'),
            '2024_03_01_000002_create_roles_tables.php'                  => (string) file_get_contents($stubs . '/create_roles_tables.php'),
            '2024_03_01_000003_create_remember_tokens_table.php'         => (string) file_get_contents($stubs . '/create_remember_tokens_table.php'),
        ];

        foreach ($files as $name => $contents) {
            file_put_contents($this->folder . '/' . $name, $contents);
        }

        return $this->folder;
    }
}
