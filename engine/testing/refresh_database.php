<?php

namespace MUCRM\engine\testing;

use MUCRM\engine\console\application;
use MUCRM\engine\console\output;
use MUCRM\engine\core\kernel;
use MUCRM\engine\database\connection;
use MUCRM\engine\support\env;

/**
 * Gives each test a clean database (use it inside a testing\test_case):
 *
 *   - on the first test, migrate:fresh creates the tables of the test database again (and runs
 *     the seeders if the test has protected bool $seed = true);
 *   - each test runs in a transaction that is undone at the end, so what it wrote disappears
 *     and the next test finds the database as it was.
 *
 * The test database comes from .env.testing (DB_DATABASE=loja_test) or the CI environment.
 * Without it, or with the same name as the .env database, the test stops before touching any table.
 *
 * To undo what was written on other connections too, list them in the test:
 *
 *   protected function connections_to_transact(): array
 *   {
 *       return ['default', 'erp'];
 *   }
 */
trait refresh_database
{
    /** Called by test_case::setUp(). */
    protected function set_up_refresh_database(): void
    {
        $this->ensure_test_database();

        if (!refresh_database_state::$migrated) {
            $arguments = ['mucrm', 'migrate:fresh', '--force'];

            if (property_exists($this, 'seed') && $this->seed === true) {
                $arguments[] = '--seed';
            }

            $out  = output::buffer();
            $code = (new application())->run($arguments, $out);

            if ($code !== 0) {
                $this->fail("migrate:fresh no banco de teste falhou (código {$code}):\n" . implode("\n", array_column($out->lines(), 'text')));
            }

            refresh_database_state::$migrated = true;
        }

        foreach ($this->connections_to_transact() as $name) {
            connection::get_instance($name)->begin_test_transaction();
        }
    }

    /** Called by test_case::tearDown(). */
    protected function tear_down_refresh_database(): void
    {
        foreach (array_reverse($this->connections_to_transact()) as $name) {
            connection::get_instance($name)->rollback_test_transaction();
        }
    }

    /** @return list<string> Connections where each test runs in a transaction. */
    protected function connections_to_transact(): array
    {
        return ['default'];
    }

    /**
     * Stops the test if the database is not a test one: DB_DATABASE has to come from
     * .env.testing (or the environment) and be different from the one in .env.
     */
    private function ensure_test_database(): void
    {
        $testing = refresh_database_state::env_file(kernel::base_path('.env.testing'))['DB_DATABASE']
            ?? (getenv('DB_DATABASE') !== false ? (string) getenv('DB_DATABASE') : null);

        if (!env::testing()) {
            $this->fail('Os testes de banco rodam com APP_ENV=testing (no phpunit.xml: <env name="APP_ENV" value="testing" force="true"/>).');
        }

        if ($testing === null || $testing === '') {
            $this->fail('Sem banco de teste: crie o .env.testing com DB_DATABASE=nome_do_banco_de_teste. O teste não usa o banco do .env.');
        }

        $development = refresh_database_state::env_file(kernel::base_path('.env'))['DB_DATABASE'] ?? null;

        if ($development !== null && strcasecmp($development, $testing) === 0) {
            $this->fail("O .env.testing aponta para o mesmo banco do .env ({$testing}): use outro, como {$testing}_test.");
        }

        $configured = (string) (connection::settings('default')['write']['database'] ?? '');

        if (strcasecmp($configured, $testing) !== 0) {
            $this->fail("O config/system.php usa o banco [{$configured}], não o do teste [{$testing}]: ele precisa ler env('DB_DATABASE').");
        }
    }
}

