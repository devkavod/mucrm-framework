<?php

namespace MUCRM\Tests\database;

use InvalidArgumentException;
use MUCRM\engine\core\config;
use MUCRM\engine\database\connection;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * TLS do pdo_sqlsrv: encrypt e trust_server_certificate no DSN.
 *
 * O ODBC Driver 18 (o que se instala hoje no Linux) cifra por padrão e confere o
 * certificado: um SQL Server com certificado próprio recusa a conexão com
 * "certificate verify failed" se o DSN não disser o que fazer.
 *
 * O teste live roda com MUCRM_TEST_SQLSRV_DSN (e _USER/_PASS para login SQL).
 */
class sqlsrv_tls_test extends TestCase
{
    private mixed $databaseConfig = null;

    protected function setUp(): void
    {
        $this->databaseConfig = config::get('system.database');
    }

    protected function tearDown(): void
    {
        connection::flush();
        config::set('system.database', $this->databaseConfig);
    }

    public function test_dsn_without_options_keeps_the_driver_default(): void
    {
        $this->assertSame('sqlsrv:Server=db,1433;Database=ERP', connection::sqlsrv_dsn('db', '1433', 'ERP'));
        $this->assertSame('sqlsrv:Server=db,1433;Database=ERP', connection::sqlsrv_dsn('db', '1433', 'ERP', ['encrypt' => null, 'trust_server_certificate' => '']));
    }

    public function test_dsn_with_encrypt_and_trust(): void
    {
        $this->assertSame(
            'sqlsrv:Server=db,1433;Database=ERP;Encrypt=1;TrustServerCertificate=1',
            connection::sqlsrv_dsn('db', '1433', 'ERP', ['encrypt' => true, 'trust_server_certificate' => true])
        );
        $this->assertSame(
            'sqlsrv:Server=db,1433;Database=ERP;Encrypt=0;TrustServerCertificate=0',
            connection::sqlsrv_dsn('db', '1433', 'ERP', ['encrypt' => false, 'trust_server_certificate' => false])
        );
        $this->assertSame(
            'sqlsrv:Server=db,1433;Database=ERP;Encrypt=strict',
            connection::sqlsrv_dsn('db', '1433', 'ERP', ['encrypt' => 'Strict'])
        );
    }

    public function test_values_from_env_arrive_as_text(): void
    {
        $this->assertSame(
            'sqlsrv:Server=db,1433;Database=ERP;Encrypt=1;TrustServerCertificate=1',
            connection::sqlsrv_dsn('db', '1433', 'ERP', ['encrypt' => 'yes', 'trust_server_certificate' => 'true'])
        );
        $this->assertSame(
            'sqlsrv:Server=db,1433;Database=ERP;Encrypt=0;TrustServerCertificate=0',
            connection::sqlsrv_dsn('db', '1433', 'ERP', ['encrypt' => 'false', 'trust_server_certificate' => 'false'])
        );
    }

    public function test_unknown_encrypt_value_is_refused(): void
    {
        // Nada de ';' entrando no DSN: um valor que não existe é erro.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('encrypt');

        connection::sqlsrv_dsn('db', '1433', 'ERP', ['encrypt' => '1;Database=master']);
    }

    public function test_settings_read_the_options_from_named_connection_and_driver_block(): void
    {
        config::set('system.database.connections.erp', [
            'driver' => 'sqlsrv', 'host' => '10.0.0.9', 'port' => '1433', 'database' => 'ERP',
            'encrypt' => true, 'trust_server_certificate' => true, 'charset' => 'ignorado',
        ]);
        config::set('system.database.sqlsrv.connection', [
            'host' => 'db', 'port' => '1433', 'database' => 'loja', 'trust_server_certificate' => true,
        ]);

        $this->assertSame(['encrypt' => true, 'trust_server_certificate' => true], connection::settings('erp')['sqlsrv']);
        $this->assertSame(['trust_server_certificate' => true], connection::settings('sqlsrv')['sqlsrv']);
    }

    public function test_live_encrypted_connection_needs_trust_for_a_self_signed_certificate(): void
    {
        $dsn = (string) getenv('MUCRM_TEST_SQLSRV_DSN');

        if ($dsn === '') {
            $this->markTestSkipped('Defina MUCRM_TEST_SQLSRV_DSN para testar contra um SQL Server real.');
        }

        if (!in_array('sqlsrv', PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('A extensão pdo_sqlsrv não está carregada.');
        }

        preg_match('/Server=([^;]+)/i', $dsn, $match);
        [$host, $port] = array_pad(explode(',', $match[1] ?? 'localhost', 2), 2, '1433');

        config::set('system.database.default', 'sqlsrv');
        config::set('system.database.sqlsrv.connection', [
            'host'     => trim($host),
            'port'     => trim($port),
            'database' => 'master',
            'username' => (string) getenv('MUCRM_TEST_SQLSRV_USER'),
            'password' => (string) getenv('MUCRM_TEST_SQLSRV_PASS'),
            'encrypt'  => true,
            'trust_server_certificate' => false,
        ]);
        connection::flush();

        // Cifrado e sem confiar: o certificado próprio do servidor de teste é recusado.
        try {
            connection::get_instance();
            $this->fail('Com encrypt e sem trust_server_certificate, o certificado próprio deveria ser recusado.');
        } catch (\RuntimeException $e) {
            $this->assertMatchesRegularExpression('/certificate|certificado|trust|SSL/i', $e->getPrevious()?->getMessage() ?? '');
        }

        // Confiando no certificado: conecta, e a conexão está mesmo cifrada.
        config::set('system.database.sqlsrv.connection.trust_server_certificate', true);
        connection::flush();

        $row = connection::get_instance()->select('SELECT encrypt_option FROM sys.dm_exec_connections WHERE session_id = @@SPID');

        $this->assertSame('TRUE', strtoupper((string) $row[0]->encrypt_option));
    }
}
