<?php

namespace MUCRM\engine\testing;

use MUCRM\engine\console\application;
use MUCRM\engine\console\output;
use MUCRM\engine\core\kernel;
use MUCRM\engine\database\connection;
use MUCRM\engine\support\env;

/**
 * Banco limpo em todo teste (use dentro de um testing\test_case):
 *
 *   - na primeira vez no processo, roda migrate:fresh no banco de teste (com os seeders
 *     se o teste tiver protected bool $seed = true);
 *   - cada teste roda numa transação desfeita no fim: o que ele gravou some, e o teste
 *     seguinte começa com o banco como estava.
 *
 * O banco de teste vem do .env.testing (DB_DATABASE=loja_test) ou do ambiente do CI. Sem
 * ele, ou com o mesmo nome do banco do .env, o teste para antes de mexer em qualquer tabela.
 *
 * Conexões nomeadas também entram na transação se o teste listar:
 *
 *   protected function connections_to_transact(): array
 *   {
 *       return ['default', 'erp'];
 *   }
 */
trait refresh_database
{
    /** Chamado pelo test_case::setUp(). */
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

    /** Chamado pelo test_case::tearDown(). */
    protected function tear_down_refresh_database(): void
    {
        foreach (array_reverse($this->connections_to_transact()) as $name) {
            connection::get_instance($name)->rollback_test_transaction();
        }
    }

    /** @return list<string> Conexões com transação por teste. */
    protected function connections_to_transact(): array
    {
        return ['default'];
    }

    /**
     * Para o teste se o banco não for de teste: DB_DATABASE precisa vir do .env.testing
     * (ou do ambiente) e ser outro que o do .env.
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

