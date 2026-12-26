<?php

namespace MUCRM\Tests\support;

use MUCRM\engine\core\config;
use MUCRM\engine\database\connection;
use MUCRM\engine\eloquent\container;
use PDO;

/**
 * Banco de verdade só do teste: cria mucrm_t_{prefixo}_* no MySQL ou no SQL Server,
 * liga o framework nele (conexão padrão, container 'db' e o driver do schema) e apaga
 * no fim. Sem MUCRM_TEST_{DRIVER}_DSN o teste é pulado.
 *
 *   $this->live_connect('sqlsrv', 'aud');   // no teste
 *   $this->live_drop();                     // no tearDown
 */
trait live_database
{
    private ?PDO $liveAdmin = null;
    private ?PDO $pdo = null;
    private string $driver = '';
    private string $database = '';
    private string $liveDsn = '';
    private mixed $liveDriverBefore = null;
    private bool $liveConfigChanged = false;

    /** @return array<string, array{0: string}> */
    public static function live_drivers(): array
    {
        return ['sqlsrv' => ['sqlsrv'], 'mysql' => ['mysql'], 'pgsql' => ['pgsql']];
    }

    private function live_connect(string $driver, string $prefix): void
    {
        $env = 'MUCRM_TEST_' . strtoupper($driver);
        $dsn = (string) getenv("{$env}_DSN");

        if ($dsn === '') {
            $this->markTestSkipped("Defina {$env}_DSN para testar contra um {$driver} real.");
        }

        if (!in_array($driver, PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped("A extensão pdo_{$driver} não está carregada.");
        }

        $user = getenv("{$env}_USER") ?: null;
        $pass = getenv("{$env}_PASS") ?: null;

        $this->driver    = $driver;
        $this->database  = "mucrm_t_{$prefix}_" . bin2hex(random_bytes(4));
        $this->liveAdmin = new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

        if (in_array($driver, ['sqlsrv', 'dblib'], true)) {
            $this->liveAdmin->exec("CREATE DATABASE [{$this->database}]");
            $key = $driver === 'sqlsrv' ? 'Database' : 'dbname';
            $dsn = (string) preg_replace("/{$key}=[^;]+/i", "{$key}={$this->database}", $dsn);
        } elseif ($driver === 'pgsql') {
            $this->liveAdmin->exec("CREATE DATABASE \"{$this->database}\"");
            $dsn = (string) preg_replace('/dbname=[^;]+/', 'dbname=' . $this->database, $dsn);
        } else {
            $this->liveAdmin->exec("CREATE DATABASE `{$this->database}`");
            $dsn = (string) preg_replace('/dbname=[^;]+/', 'dbname=' . $this->database, $dsn);
        }

        // O schema escolhe a gramática pelo system.database.default.
        $this->liveDriverBefore  = config('system.database.default');
        $this->liveConfigChanged = true;
        config::set('system.database.default', $driver);

        $this->pdo = new PDO($dsn, $user, $pass, connection::pdo_options($driver, 30));
        container::set('db', connection::swap_for_test($this->pdo));
        $this->liveDsn = $dsn;

        // O FreeTDS abre a sessão com as opções ANSI desligadas; o framework liga ao conectar.
        if ($driver === 'dblib') {
            $this->pdo->exec('SET ANSI_NULLS, QUOTED_IDENTIFIER, ANSI_PADDING, ANSI_WARNINGS, ARITHABORT, CONCAT_NULL_YIELDS_NULL ON');
        }
    }

    /** Outra conexão com o mesmo banco do teste (disputas entre dois processos). */
    private function live_second_pdo(): PDO
    {
        $env = 'MUCRM_TEST_' . strtoupper($this->driver);

        return new PDO($this->liveDsn, getenv("{$env}_USER") ?: null, getenv("{$env}_PASS") ?: null, connection::pdo_options($this->driver, 30));
    }

    private function live_drop(): void
    {
        $this->pdo = null;
        container::set('db', null);
        connection::flush();

        if ($this->liveConfigChanged) {
            config::set('system.database.default', $this->liveDriverBefore);
            $this->liveConfigChanged = false;
        }

        if ($this->liveAdmin !== null && $this->database !== '') {
            if (in_array($this->driver, ['sqlsrv', 'dblib'], true)) {
                $this->liveAdmin->exec("ALTER DATABASE [{$this->database}] SET SINGLE_USER WITH ROLLBACK IMMEDIATE");
                $this->liveAdmin->exec("DROP DATABASE [{$this->database}]");
            } elseif ($this->driver === 'pgsql') {
                // WITH (FORCE): derruba conexões que ficaram abertas (PostgreSQL 13+).
                $this->liveAdmin->exec("DROP DATABASE IF EXISTS \"{$this->database}\" WITH (FORCE)");
            } else {
                $this->liveAdmin->exec("DROP DATABASE IF EXISTS `{$this->database}`");
            }
        }

        $this->liveAdmin = null;
        $this->database  = '';
    }
}
