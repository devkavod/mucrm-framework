<?php

namespace MUCRM\Tests\testing;

use MUCRM\engine\core\kernel;
use MUCRM\engine\database\connection;
use MUCRM\engine\http\headers;
use MUCRM\engine\http\response_finished;
use MUCRM\engine\support\env;
use MUCRM\engine\support\request;
use MUCRM\Tests\support\fake_pdo;
use PHPUnit\Framework\TestCase;

/**
 * As peças que deixam o kernel rodar dentro do PHPUnit: cabeçalhos guardados em memória,
 * terminate() no lugar do exit, buffers do PHPUnit preservados, request() que se renova,
 * .env.testing e a transação do teste com after_commit.
 */
class in_process_plumbing_test extends TestCase
{
    protected function tearDown(): void
    {
        headers::release();
        kernel::in_process(false);
        request::forget_current();
        connection::flush();
        putenv('APP_ENV');
        env::reset();
    }

    // ─── headers ─────────────────────────────────────────────────────────────

    public function test_headers_are_kept_in_memory_while_capturing(): void
    {
        headers::capture();

        $this->assertTrue(headers::capturing());
        $this->assertFalse(headers::sent(), 'guardando em memória, nunca "já enviados"');
        $this->assertSame(200, headers::status_code());

        headers::set('Content-Type: application/json');
        headers::set('Content-Type: text/csv; charset=UTF-8');
        headers::set('Vary: Accept', false);
        headers::set('Vary: X-Inertia', false);
        headers::set('HTTP/1.1 422 Unprocessable Content', true, 422);

        $this->assertSame(422, headers::status_code());
        $this->assertSame(['Content-Type: text/csv; charset=UTF-8', 'Vary: Accept', 'Vary: X-Inertia'], headers::all());
        $this->assertSame('X-Inertia', headers::get('vary'), 'o último com o nome');

        headers::remove('Vary');
        $this->assertSame(['Content-Type: text/csv; charset=UTF-8'], headers::all());

        headers::status(204);
        $this->assertSame(204, headers::status_code());
    }

    public function test_location_without_status_is_302_and_status_line_sets_code(): void
    {
        headers::capture();
        headers::set('Location: /clientes');
        $this->assertSame(302, headers::status_code());

        headers::capture();
        headers::set('HTTP/1.1 201 Created');
        headers::set('Location: /pedidos/7');
        $this->assertSame(201, headers::status_code(), 'como o PHP: Location não troca um 201 nem um 3xx');

        headers::capture();
        headers::set('HTTP/1.1 404 Not Found');
        headers::set('Location: /');
        $this->assertSame(302, headers::status_code());

        headers::capture();
        headers::set('Location: /entrar', true, 303);
        $this->assertSame(303, headers::status_code());
    }

    public function test_cookies_are_listed_as_set_cookie(): void
    {
        headers::capture();
        headers::cookie('XSRF-TOKEN', 'abc 123', ['path' => '/', 'samesite' => 'Lax']);

        $this->assertSame(['XSRF-TOKEN' => ['value' => 'abc 123', 'options' => ['path' => '/', 'samesite' => 'Lax']]], headers::cookies());
        $this->assertContains('Set-Cookie: XSRF-TOKEN=abc%20123', headers::all());

        headers::remove('Set-Cookie');
        $this->assertSame([], headers::cookies());

        headers::set('X-Pedido: 7');
        headers::cookie('lembrar', 'sim');
        headers::remove();
        $this->assertSame([], headers::all());
    }

    public function test_release_goes_back_to_php_and_forgets(): void
    {
        headers::capture();
        headers::set('X-Fatura: 10');
        headers::release();

        $this->assertFalse(headers::capturing());
        // No CLI o PHP descarta header(): a lista dele fica vazia.
        $this->assertSame([], headers::all());
        headers::capture();
        $this->assertSame([], headers::all(), 'capture() começa do zero');
    }

    // ─── kernel ──────────────────────────────────────────────────────────────

    public function test_terminate_throws_only_in_process(): void
    {
        kernel::in_process(true, ob_get_level());
        $this->assertTrue(kernel::running_in_process());

        try {
            kernel::terminate();
        } catch (response_finished $finished) {
            $this->assertInstanceOf(\Error::class, $finished, 'um catch (\Exception) do app não engole');
            $this->assertNotInstanceOf(\Exception::class, $finished);
        }

        kernel::in_process(false);
        $this->assertFalse(kernel::running_in_process());
    }

    public function test_flush_output_buffers_keeps_phpunit_buffers_and_cleans_the_response(): void
    {
        $phpunit = ob_get_level();

        ob_start();
        $floor = ob_get_level();
        kernel::in_process(true, $floor);

        echo 'parte da página';
        ob_start();
        echo 'view aninhada';

        kernel::flush_output_buffers();

        $this->assertSame($floor, ob_get_level(), 'o buffer da resposta continua aberto');
        $this->assertSame('', ob_get_contents(), 'mas vazio, como a página de erro espera');

        echo 'página 404';
        $this->assertSame('página 404', ob_get_clean());
        $this->assertSame($phpunit, ob_get_level());
    }

    // ─── request ─────────────────────────────────────────────────────────────

    public function test_request_is_renewed_and_reads_the_raw_body(): void
    {
        $server = $_SERVER;

        try {
            $_GET                    = ['pagina' => '2'];
            $_POST                   = [];
            $_SERVER['CONTENT_TYPE'] = 'application/json';

            request::forget_current('{"cliente":"Padaria Sol","itens":[1,2]}');
            $first = request();

            $this->assertSame('Padaria Sol', request('cliente'));
            $this->assertSame('2', request('pagina'));
            $this->assertSame($first, request(), 'a mesma requisição até forget_current()');
            $this->assertSame('{"cliente":"Padaria Sol","itens":[1,2]}', request::raw_body());

            unset($_SERVER['CONTENT_TYPE']);
            $_GET  = [];
            $_POST = ['cliente' => 'Mercado Central'];
            request::forget_current();

            $this->assertNotSame($first, request());
            $this->assertSame('Mercado Central', request('cliente'));
        } finally {
            $_SERVER = $server;
            $_GET    = [];
            $_POST   = [];
        }
    }

    // ─── .env.testing ────────────────────────────────────────────────────────

    public function test_env_testing_is_read_over_env_only_in_tests(): void
    {
        $dir = sys_get_temp_dir() . '/mucrm_envtesting_' . bin2hex(random_bytes(3));
        mkdir($dir);
        file_put_contents($dir . '/.env', "DB_DATABASE=loja\nDB_HOST=10.0.0.5\nMAIL_DRIVER=smtp\n");
        file_put_contents($dir . '/.env.testing', "DB_DATABASE=loja_test\nMAIL_DRIVER=array\n");

        try {
            env::load($dir);
            $this->assertSame('loja', env::get('DB_DATABASE'));
            $this->assertFalse(env::testing());
            $this->assertCount(1, env::files($dir), 'fora dos testes, só o .env');

            putenv('APP_ENV=testing');
            env::load($dir);

            $this->assertTrue(env::testing());
            $this->assertSame('loja_test', env::get('DB_DATABASE'), 'o .env.testing vale mais');
            $this->assertSame('array', env::get('MAIL_DRIVER'));
            $this->assertSame('10.0.0.5', env::get('DB_HOST'), 'o que o .env.testing não tem vem do .env');
            $this->assertCount(2, env::files($dir));
        } finally {
            @unlink($dir . '/.env');
            @unlink($dir . '/.env.testing');
            @rmdir($dir);
        }
    }

    // ─── transação do teste ──────────────────────────────────────────────────

    public function test_test_transaction_undoes_everything_and_keeps_after_commit_working(): void
    {
        $pdo = new fake_pdo('mysql');
        $pdo->exec('CREATE TABLE orders (id INTEGER PRIMARY KEY AUTOINCREMENT, number TEXT)');
        $db = connection::swap_for_test($pdo);

        $db->begin_test_transaction();
        $this->assertSame(1, $db->transaction_level());
        $this->assertSame(1, $db->transaction_base());

        $events = [];

        // Fora de uma transação do app (só a do teste): roda na hora.
        connection::after_commit(function () use (&$events) {
            $events[] = 'direto';
        });

        // Transação do app: vira savepoint; o commit dela roda o after_commit.
        $db->transaction(function () use ($db, &$events) {
            $db->prepare('INSERT INTO orders (number) VALUES (?)')->execute(['PED-1']);

            connection::after_commit(function () use (&$events) {
                $events[] = 'pedido 1 confirmado';
            });

            // Aninhada: só roda quando a do app termina.
            $db->transaction(function () use (&$events) {
                connection::after_commit(function () use (&$events) {
                    $events[] = 'estoque baixado';
                });
            });

            $this->assertSame(['direto'], $events, 'nada antes do commit do app');
        });

        $this->assertSame(['direto', 'pedido 1 confirmado', 'estoque baixado'], $events);

        // Transação do app que falha: desfaz só ela e descarta o after_commit.
        try {
            $db->transaction(function () use ($db, &$events) {
                $db->prepare('INSERT INTO orders (number) VALUES (?)')->execute(['PED-2']);
                connection::after_commit(function () use (&$events) {
                    $events[] = 'não deveria';
                });

                throw new \RuntimeException('estoque insuficiente');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame(['PED-1'], $pdo->query('SELECT number FROM orders')->fetchAll(\PDO::FETCH_COLUMN));
        $this->assertNotContains('não deveria', $events);
        $this->assertSame(1, $db->transaction_level());

        // O app deixou uma transação aberta (erro no meio): o fim do teste desfaz tudo.
        $db->beginTransaction();
        $db->prepare('INSERT INTO orders (number) VALUES (?)')->execute(['PED-3']);

        $db->rollback_test_transaction();

        $this->assertSame(0, $db->transaction_level());
        $this->assertSame(0, $db->transaction_base());
        $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn());
    }

    public function test_without_test_transaction_after_commit_waits_for_the_outer_commit(): void
    {
        $pdo = new fake_pdo('mysql');
        $pdo->exec('CREATE TABLE orders (id INTEGER PRIMARY KEY AUTOINCREMENT, number TEXT)');
        $db = connection::swap_for_test($pdo);

        $events = [];

        $db->transaction(function () use ($db, &$events) {
            $db->transaction(function () use (&$events) {
                connection::after_commit(function () use (&$events) {
                    $events[] = 'nota emitida';
                });
            });

            $this->assertSame([], $events, 'o savepoint não é o commit de fora');
        });

        $this->assertSame(['nota emitida'], $events);
        $this->assertSame(0, $db->transaction_base());
    }
}
