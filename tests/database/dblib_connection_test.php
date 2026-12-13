<?php

namespace MUCRM\Tests\database;

use InvalidArgumentException;
use MUCRM\engine\core\config;
use MUCRM\engine\database\connection;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Conexão PDO_DBLIB (FreeTDS): DSN e opções do PDO.
 *
 * Roda sem a extensão pdo_dblib: confere o que o framework entrega ao PDO.
 * O comportamento do driver de verdade fica em sqlserver_uuid_live_test.
 */
class dblib_connection_test extends TestCase
{
    private mixed $databaseConfig = null;

    protected function setUp(): void
    {
        $this->databaseConfig = config::get('system.database');
    }

    protected function tearDown(): void
    {
        config::set('system.database', $this->databaseConfig);
    }

    public function test_dsn_sends_utf8_by_default(): void
    {
        config::set('system.database.dblib.connection', []);

        $this->assertSame('dblib:host=db:1433;dbname=MuOnline;charset=UTF-8', connection::dblib_dsn('db', '1433', 'MuOnline'));
    }

    public function test_dsn_accepts_charset_and_tds_version_from_config(): void
    {
        config::set('system.database.dblib.connection', ['charset' => 'CP1252', 'version' => '7.3']);

        $this->assertSame(
            'dblib:host=db:1433;dbname=MuOnline;charset=CP1252;version=7.3',
            connection::dblib_dsn('db', '1433', 'MuOnline')
        );
    }

    public function test_empty_charset_leaves_it_to_freetds_conf(): void
    {
        config::set('system.database.dblib.connection', ['charset' => '']);

        $this->assertSame('dblib:host=db:1433;dbname=MuOnline', connection::dblib_dsn('db', '1433', 'MuOnline'));
    }

    public function test_dsn_rejects_values_that_would_open_another_option(): void
    {
        config::set('system.database.dblib.connection', ['charset' => 'UTF-8;dbname=master']);

        $this->expectException(InvalidArgumentException::class);

        connection::dblib_dsn('db', '1433', 'MuOnline');
    }

    public function test_dblib_options(): void
    {
        $options = connection::pdo_options('dblib', 25);

        $this->assertSame(PDO::ERRMODE_EXCEPTION, $options[PDO::ATTR_ERRMODE]);
        $this->assertTrue($options[PDO::ATTR_EMULATE_PREPARES]);
        $this->assertSame(25, $options[PDO::ATTR_TIMEOUT]);
    }

    public function test_dblib_asks_for_uniqueidentifier_as_text_when_the_driver_offers_it(): void
    {
        $attribute = connection::dblib_stringify_uuid_attribute();
        $options   = connection::pdo_options('dblib', 30);

        if ($attribute === null) {
            // Sem pdo_dblib nesta máquina: nenhuma chave desconhecida vai para o PDO.
            $this->assertSame(
                [PDO::ATTR_ERRMODE, PDO::ATTR_DEFAULT_FETCH_MODE, PDO::ATTR_CASE, PDO::ATTR_EMULATE_PREPARES, PDO::ATTR_TIMEOUT],
                array_keys($options)
            );

            return;
        }

        $this->assertTrue($options[$attribute]);
    }

    public function test_other_drivers_keep_their_options(): void
    {
        $base = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ,
            PDO::ATTR_CASE               => PDO::CASE_NATURAL,
        ];

        $this->assertSame($base + [
            PDO::ATTR_STRINGIFY_FETCHES => false,
            PDO::ATTR_TIMEOUT           => 30,
        ], connection::pdo_options('mysql', 30));

        $this->assertSame($base + [
            PDO::ATTR_STRINGIFY_FETCHES => false,
            PDO::ATTR_EMULATE_PREPARES  => true,
            PDO::ATTR_TIMEOUT           => 30,
            PDO::ATTR_PERSISTENT        => false,
            PDO::ATTR_AUTOCOMMIT        => true,
        ], connection::pdo_options('pgsql', 30));

        if (defined('PDO::SQLSRV_ATTR_ENCODING')) {
            $sqlsrv = $base + [PDO::SQLSRV_ATTR_ENCODING => PDO::SQLSRV_ENCODING_UTF8];

            // '0.30' em vez de '.30' em DECIMAL menor que 1 (pdo_sqlsrv 5.6+).
            if (defined('PDO::SQLSRV_ATTR_FORMAT_DECIMALS')) {
                $sqlsrv[PDO::SQLSRV_ATTR_FORMAT_DECIMALS] = true;
            }

            $this->assertSame($sqlsrv, connection::pdo_options('sqlsrv', 30));
        }
    }
}
