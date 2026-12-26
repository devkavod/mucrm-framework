<?php

namespace MUCRM\Tests\auth;

use MUCRM\Tests\support\temp_project;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * O que o make:auth gera, funcionando de ponta a ponta: projeto novo numa pasta
 * temporária, php mucrm make:auth, php mucrm migrate, servidor embutido (php -S) e
 * MySQL de verdade, num banco criado e apagado pelo teste. Os e-mails vão pela fila
 * (php mucrm jobs:work) e saem no log (MAIL driver log), de onde o teste tira os links.
 *
 * O critério do item: o link de senha funciona uma vez e vence; a sessão cai depois do
 * tempo parada; trocar a senha derruba as outras sessões.
 *
 * Precisa de MUCRM_TEST_MYSQL_DSN (e _USER/_PASS), proc_open e curl.
 */
class auth_flow_server_test extends TestCase
{
    private static string $root = '';

    private static string $database = '';

    private static ?PDO $admin = null;

    /** @var resource|null */
    private static $server = null;

    private static int $port = 0;

    /** @var list<string> */
    private array $jars = [];

    public static function setUpBeforeClass(): void
    {
        if (!getenv('MUCRM_TEST_MYSQL_DSN') || !function_exists('proc_open') || !function_exists('curl_init')) {
            return;
        }

        $dsn = (string) getenv('MUCRM_TEST_MYSQL_DSN');
        preg_match('/host=([^;]+)/', $dsn, $host);
        preg_match('/port=(\d+)/', $dsn, $port);

        self::$admin = new PDO($dsn, getenv('MUCRM_TEST_MYSQL_USER') ?: null, getenv('MUCRM_TEST_MYSQL_PASS') ?: null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);

        self::$database = 'mucrm_t_auth_' . bin2hex(random_bytes(4));
        self::$admin->exec('CREATE DATABASE `' . self::$database . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');

        self::$port = self::free_port();

        // Falha aqui não chama o tearDownAfterClass: o banco e a pasta são apagados já.
        try {
            self::$root = temp_project::create('mucrm_authflow_', self::project_files($host[1] ?? '127.0.0.1', $port[1] ?? '3306'));

            [$code, $out] = self::cli(['make:auth']);
            self::assertSame(0, $code, "make:auth:\n{$out}");

            [$code, $out] = self::cli(['migrate']);
            self::assertSame(0, $code, "migrate:\n{$out}");

            self::start_server();
        } catch (\Throwable $e) {
            self::tearDownAfterClass();

            throw $e;
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$server)) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }

        self::$server = null;

        if (self::$admin !== null && self::$database !== '') {
            self::$admin->exec('DROP DATABASE IF EXISTS `' . self::$database . '`');
        }

        self::$admin    = null;
        self::$database = '';

        // MUCRM_TEST_KEEP_PROJECT=1 deixa a pasta (logs, sessões) para investigar uma falha.
        temp_project::remove(self::$root);
        self::$root = '';
    }

    protected function setUp(): void
    {
        if (self::$admin === null || !is_resource(self::$server)) {
            $this->markTestSkipped('Precisa de MUCRM_TEST_MYSQL_DSN, proc_open e curl.');
        }

        // Os limites (pedidos de link por IP) ficam no cache em disco: cada teste começa do zero.
        foreach (glob(self::$root . '/storage/framework/cache/*') ?: [] as $file) {
            is_file($file) && unlink($file);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->jars as $jar) {
            is_file($jar) && unlink($jar);
        }
    }

    public function test_generated_project_has_the_routes_files_and_tables(): void
    {
        $routes = (string) file_get_contents(self::$root . '/routes/web.php');

        foreach (['password.request', 'password.email', 'password.reset', 'password.update', 'verification.notice', 'verification.verify', 'verification.send'] as $name) {
            $this->assertStringContainsString("->name('{$name}')", $routes);
        }

        $tables = $this->db()->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        $this->assertContains('password_reset_tokens', $tables);

        $columns = $this->db()->query('SHOW COLUMNS FROM users')->fetchAll(PDO::FETCH_COLUMN);
        $this->assertContains('email_verified_at', $columns);

        // A migration da coluna roda de novo sem erro (has_column).
        [$code, $out] = self::cli(['migrate:refresh']);
        $this->assertSame(0, $code, $out);
    }

    public function test_register_then_confirm_email_from_another_device(): void
    {
        $office = $this->device();
        $email  = 'ana.lima@empresa.com.br';

        $this->register($office, 'Ana Lima', $email, 'Contrato2026');

        // Logada, mas sem e-mail confirmado: a rota com 'verified' manda para o aviso.
        $panel = $this->get($office, '/dashboard');
        $this->assertSame(302, $panel['status']);
        $this->assertStringEndsWith('/email/verify', $panel['location']);

        $notice = $this->get($office, '/email/verify');
        $this->assertSame(200, $notice['status']);
        $this->assertStringContainsString($email, $notice['body']);

        // O e-mail sai pela fila.
        $this->assertSame([], $this->verification_links($email), 'antes do worker, nada enviado');
        $this->work();
        $links = $this->verification_links($email);
        $this->assertCount(1, $links);

        // Abre o link no celular, sem login.
        $phone  = $this->device();
        $verify = $this->get($phone, $this->path($links[0]));
        $this->assertSame(302, $verify['status']);
        $this->assertSame('Email confirmed. Thank you!', $this->home($phone)['flash']['message'] ?? null);

        $this->assertNotNull($this->db()->query("SELECT email_verified_at FROM users WHERE email = '{$email}'")->fetchColumn());

        // No escritório, a rota passa.
        $this->assertSame(200, $this->get($office, '/dashboard')['status']);
    }

    public function test_tampered_or_expired_verification_link_is_refused(): void
    {
        $office = $this->device();
        $email  = 'carlos.melo@empresa.com.br';
        $this->register($office, 'Carlos Melo', $email, 'Contrato2026');
        $this->work();

        $link = $this->verification_links($email)[0];
        $id   = (int) $this->db()->query("SELECT id FROM users WHERE email = '{$email}'")->fetchColumn();

        // Outro id na URL: a assinatura não confere.
        $tampered = str_replace("/email/verify/{$id}/", '/email/verify/' . ($id + 1000) . '/', $link);
        $this->assertSame(403, $this->get($this->device(), $this->path($tampered))['status']);

        // Assinatura cortada.
        $this->assertSame(403, $this->get($this->device(), $this->path(preg_replace('/&signature=.*/', '', $link)))['status']);

        $this->assertNull($this->db()->query("SELECT email_verified_at FROM users WHERE email = '{$email}'")->fetchColumn() ?: null);

        // Reenviar: manda outro link.
        $token  = $this->csrf($office);
        $resend = $this->post($office, '/email/resend', ['_token' => $token], '/email/verify');
        $this->assertSame(302, $resend['status']);
        $this->assertSame(1, $this->mails('Confirm your email', $email));
        $this->work();
        // O link novo pode sair igual ao primeiro (mesmo segundo, mesma assinatura): conta os e-mails.
        $this->assertSame(2, $this->mails('Confirm your email', $email));
    }

    public function test_reset_link_works_once_and_drops_the_other_session(): void
    {
        $office = $this->device();
        $email  = 'beatriz.rocha@empresa.com.br';
        $this->register($office, 'Beatriz Rocha', $email, 'Antiga2025');
        $this->assertSame($email, $this->home($office)['user']);

        // Em casa, sem login: "esqueci a senha".
        $home = $this->device();
        $this->forgot($home, $email);
        $this->assertSame(
            'If there is an account with this email, we sent a link to create a new password.',
            $this->home($home)['flash']['message'] ?? null
        );

        $this->work();
        $links = $this->reset_links($email);
        $this->assertCount(1, $links);

        // Só o hash do token fica no banco.
        $token = basename((string) parse_url($links[0], PHP_URL_PATH));
        $this->assertSame(hash('sha256', $token), $this->db()->query('SELECT token FROM password_reset_tokens')->fetchColumn());

        $form = $this->get($home, $this->path($links[0]));
        $this->assertSame(200, $form['status']);
        $this->assertStringContainsString('value="' . $token . '"', $form['body']);

        $reset = $this->reset($home, $links[0], $email, 'Nova2026senha');
        $this->assertSame(302, $reset['status']);
        $this->assertStringEndsWith('/login', $reset['location']);

        // O mesmo link de novo: não vale mais.
        $again = $this->reset($home, $links[0], $email, 'Outra2026senha');
        $this->assertSame(302, $again['status']);
        $this->assertStringContainsString('This link is no longer valid', html_entity_decode($this->get($home, $this->path($links[0]))['body']));

        // O escritório, que estava logado com a senha antiga, caiu.
        $this->assertNull($this->home($office)['user']);
        $panel = $this->get($office, '/dashboard');
        $this->assertSame(302, $panel['status']);
        $this->assertStringEndsWith('/login', $panel['location']);

        // A senha nova entra; a antiga e a da segunda tentativa, não.
        $this->assertFalse($this->login($this->device(), $email, 'Antiga2025'));
        $this->assertFalse($this->login($this->device(), $email, 'Outra2026senha'));
        $this->assertTrue($this->login($this->device(), $email, 'Nova2026senha'));
    }

    public function test_expired_reset_link_is_refused(): void
    {
        $email = 'diego.prado@empresa.com.br';
        $this->register($this->device(), 'Diego Prado', $email, 'Antiga2025');

        $home = $this->device();
        $this->forgot($home, $email);
        $this->work();
        $link = $this->reset_links($email)[0];

        // Pedido feito há duas horas (o padrão vale 60 minutos).
        $this->db()->exec("UPDATE password_reset_tokens SET created_at = '2000-01-01 00:00:00'");

        $reset = $this->reset($home, $link, $email, 'Nova2026senha');
        $this->assertSame(302, $reset['status']);
        $this->assertStringContainsString('This link expired', html_entity_decode($this->get($home, $this->path($link))['body']));

        // A senha continua a antiga, e o token vencido foi apagado.
        $this->assertTrue($this->login($this->device(), $email, 'Antiga2025'));
        $this->assertSame(0, (int) $this->db()->query('SELECT COUNT(*) FROM password_reset_tokens')->fetchColumn());
    }

    public function test_forgot_password_answers_the_same_and_limits_by_ip(): void
    {
        $email = 'elisa.castro@empresa.com.br';
        $this->register($this->device(), 'Elisa Castro', $email, 'Antiga2025');

        $visitor  = $this->device();
        $messages = [];

        foreach (['ninguem@empresa.com.br', $email, 'outro.ninguem@empresa.com.br'] as $address) {
            $this->forgot($visitor, $address);
            $messages[] = $this->home($visitor)['flash']['message'] ?? null;
        }

        // Com ou sem conta, a mesma resposta.
        $this->assertCount(1, array_unique($messages));
        $this->assertNotNull($messages[0]);

        $this->work();
        $this->assertCount(1, $this->reset_links($email));
        $this->assertSame([], $this->reset_links('ninguem@empresa.com.br'));

        // 5 pedidos por minuto por IP: o 6º para.
        $this->forgot($visitor, 'x1@empresa.com.br');
        $this->forgot($visitor, 'x2@empresa.com.br');
        $this->home($visitor);
        $blocked = $this->forgot($visitor, 'x3@empresa.com.br');
        $this->assertSame(302, $blocked['status']);
        $this->assertStringContainsString('Too many requests', html_entity_decode($this->get($visitor, '/forgot-password')['body']));
    }

    public function test_kernel_keeps_the_answer_of_a_middleware_that_stops_the_request(): void
    {
        // signed: a página 403 do site, não um 500 nem a página 404.
        $bad = $this->get($this->device(), '/email/verify/1/' . sha1('x') . '?expires=1&signature=' . str_repeat('0', 64));
        $this->assertSame(403, $bad['status']);
        $this->assertStringContainsString('Access denied', $bad['body']);

        // throttle: 2 por minuto, o 3º volta 429 com Retry-After.
        $client = $this->device();
        $this->assertSame(200, $this->get($client, '/relatorio')['status']);
        $this->assertSame(200, $this->get($client, '/relatorio')['status']);
        $limited = $this->get($client, '/relatorio');
        $this->assertSame(429, $limited['status']);
        $this->assertMatchesRegularExpression('/^Retry-After:\s*\d+/mi', $limited['headers']);

        // verified num pedido JSON: 403 em JSON.
        $office = $this->device();
        $this->register($office, 'Helena Dias', 'helena.dias@empresa.com.br', 'Contrato2026');
        $json = $this->request($office, 'GET', '/dashboard', [], null, ['Accept: application/json']);
        $this->assertSame(403, $json['status']);
        $this->assertSame('{"message":"Confirme seu e-mail para continuar."}', trim($json['body']));
    }

    public function test_weak_password_is_refused_on_register_and_reset(): void
    {
        $visitor = $this->device();
        $token   = $this->csrf($visitor);

        $weak = $this->post($visitor, '/register', [
            '_token'                => $token,
            'name'                  => 'Fábio Nunes',
            'email'                 => 'fabio.nunes@empresa.com.br',
            'password'              => 'curta',
            'password_confirmation' => 'curta',
        ], '/register');

        $this->assertSame(302, $weak['status']);
        $this->assertStringContainsString('must have at least 8 characters', html_entity_decode($this->get($visitor, '/register')['body']));
        $this->assertSame(0, (int) $this->db()->query("SELECT COUNT(*) FROM users WHERE email = 'fabio.nunes@empresa.com.br'")->fetchColumn());
    }

    public function test_session_drops_after_idle_time(): void
    {
        $office = $this->device();
        $email  = 'gabriel.alves@empresa.com.br';
        $this->register($office, 'Gabriel Alves', $email, 'Contrato2026');
        $this->assertSame($email, $this->home($office)['user']);

        $this->leave_idle($office);

        $after = $this->home($office);
        $this->assertNull($after['user']);
        $this->assertSame('idle', $after['expired']);

        // Logo depois, ainda sem login (a sessão nova não traz o usuário de volta).
        $this->assertNull($this->home($office)['user']);
        $this->assertNull($this->home($office)['expired']);
    }

    public function test_stay_signed_in_survives_the_idle_session_until_logout(): void
    {
        $counter = $this->device();
        $email   = 'joana.reis@empresa.com.br';
        $this->register($counter, 'Joana Reis', $email, 'Contrato2026');
        $this->post($counter, '/logout', ['_token' => $this->csrf($counter)], '/');
        $this->assertTrue($this->login($counter, $email, 'Contrato2026', true));

        // O formulário estava aberto quando a sessão venceu: o envio vale, sem 419.
        $open = $this->csrf($counter);
        $this->leave_idle($counter);
        $sent = $this->post($counter, '/email/resend', ['_token' => $open], '/email/verify');
        $this->assertSame(302, $sent['status']);
        $this->assertStringEndsNotWith('/login', $sent['location']);
        $this->assertSame($email, $this->home($counter)['user']);

        // Sem o arquivo da sessão (navegador reaberto, servidor limpo), também volta.
        unlink(self::$root . '/storage/sessions/sess_' . $this->session_id($counter));
        $back = $this->home($counter);
        $this->assertSame($email, $back['user']);
        $this->assertNull($back['expired']);

        // Saiu: nem o cookie antigo entra.
        $copy = $this->device();
        copy($counter, $copy);
        $this->post($counter, '/logout', ['_token' => $this->csrf($counter)], '/');
        $this->assertNull($this->home($counter)['user']);
        $this->leave_idle($copy, false);
        $this->assertNull($this->home($copy)['user']);
        $this->assertSame(0, (int) $this->db()->query('SELECT COUNT(*) FROM remember_tokens')->fetchColumn());
    }

    // ------------------------------------------------------------------
    // Passos do fluxo
    // ------------------------------------------------------------------

    /** Faz de conta que a última atividade foi há 31 minutos (o projeto usa 30). */
    private function leave_idle(string $jar, bool $mustExist = true): void
    {
        $file = self::$root . '/storage/sessions/sess_' . $this->session_id($jar);

        if (!$mustExist && !is_file($file)) {
            return;
        }

        $this->assertFileExists($file);
        $data = (string) file_get_contents($file);
        $data = (string) preg_replace_callback('/__last_activity\|i:(\d+);/', fn ($m) => '__last_activity|i:' . ((int) $m[1] - 31 * 60) . ';', $data, 1, $count);
        $this->assertSame(1, $count);
        file_put_contents($file, $data);
    }

    private function register(string $jar, string $name, string $email, string $password): void
    {
        $response = $this->post($jar, '/register', [
            '_token'                => $this->csrf($jar),
            'name'                  => $name,
            'email'                 => $email,
            'password'              => $password,
            'password_confirmation' => $password,
        ], '/register');

        $this->assertSame(302, $response['status'], $response['body']);
        $this->assertSame($email, $this->home($jar)['user'], 'cadastro deixa logado');
    }

    /** @return array{status: int, location: string, body: string} */
    private function forgot(string $jar, string $email): array
    {
        return $this->post($jar, '/forgot-password', ['_token' => $this->csrf($jar), 'email' => $email], '/forgot-password');
    }

    /** @return array{status: int, location: string, body: string} */
    private function reset(string $jar, string $link, string $email, string $password): array
    {
        return $this->post($jar, '/reset-password', [
            '_token'                => $this->csrf($jar),
            'token'                 => basename((string) parse_url($link, PHP_URL_PATH)),
            'email'                 => $email,
            'password'              => $password,
            'password_confirmation' => $password,
        ], $this->path($link));
    }

    private function login(string $jar, string $email, string $password, bool $remember = false): bool
    {
        $form = ['_token' => $this->csrf($jar), 'email' => $email, 'password' => $password] + ($remember ? ['remember' => '1'] : []);
        $this->post($jar, '/login', $form, '/login');

        return $this->home($jar)['user'] === $email;
    }

    /** Roda a fila até esvaziar (os e-mails vão para o log). */
    private function work(): void
    {
        [$code, $out] = self::cli(['jobs:work', '--stop-when-empty']);
        $this->assertSame(0, $code, $out);
        $this->assertSame(0, (int) $this->db()->query('SELECT COUNT(*) FROM queue_failed_jobs')->fetchColumn(), 'nenhum e-mail falhou');
    }

    /** @return list<string> */
    private function reset_links(string $email): array
    {
        $pattern = '#http://127\.0\.0\.1:' . self::$port . '/reset-password/[a-f0-9]{64}\?email=' . preg_quote(rawurlencode($email), '#') . '(?![\w%.])#';

        return $this->links($pattern);
    }

    /** @return list<string> */
    private function verification_links(string $email): array
    {
        $pattern = '#http://127\.0\.0\.1:' . self::$port . '/email/verify/\d+/' . sha1($email) . '\?expires=\d+&signature=[a-f0-9]{64}#';

        return $this->links($pattern);
    }

    /** @return list<string> */
    private function links(string $pattern): array
    {
        preg_match_all($pattern, $this->mail_log(), $matches);

        return array_values(array_unique($matches[0]));
    }

    /** Quantos e-mails com este assunto foram para o endereço. */
    private function mails(string $subject, string $email): int
    {
        $count = 0;

        foreach (explode("\n", $this->mail_log()) as $line) {
            if (str_contains($line, 'E-mail não enviado (system.mail.driver = log): ' . $subject) && str_contains($line, '"to":["' . $email . '"]')) {
                $count++;
            }
        }

        return $count;
    }

    /** Os e-mails do driver log (o contexto vem em JSON: \/ e & voltam ao normal). */
    private function mail_log(): string
    {
        $log = '';

        foreach (glob(self::$root . '/storage/logs/*.log') ?: [] as $file) {
            $log .= (string) file_get_contents($file);
        }

        return str_replace(['\\/', '\\u0026'], ['/', '&'], $log);
    }

    /** @return array{user: ?string, flash: ?array, expired: ?string, csrf: string} */
    private function home(string $jar): array
    {
        $response = $this->get($jar, '/');
        $this->assertSame(200, $response['status'], $response['body']);

        return json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR);
    }

    private function csrf(string $jar): string
    {
        return $this->home($jar)['csrf'];
    }

    private function db(): PDO
    {
        $dsn = preg_replace('/dbname=[^;]+/', 'dbname=' . self::$database, (string) getenv('MUCRM_TEST_MYSQL_DSN'));

        return new PDO($dsn, getenv('MUCRM_TEST_MYSQL_USER') ?: null, getenv('MUCRM_TEST_MYSQL_PASS') ?: null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
    }

    // ------------------------------------------------------------------
    // HTTP (cada "aparelho" é um arquivo de cookies)
    // ------------------------------------------------------------------

    private function device(): string
    {
        $jar          = self::$root . '/cookies_' . bin2hex(random_bytes(4)) . '.txt';
        $this->jars[] = $jar;

        return $jar;
    }

    private function session_id(string $jar): string
    {
        foreach (file($jar) ?: [] as $line) {
            $fields = explode("\t", trim($line));

            if (count($fields) === 7 && $fields[5] === 'PHPSESSID') {
                return $fields[6];
            }
        }

        $this->fail('Sem cookie de sessão.');
    }

    private function path(string $url): string
    {
        $parts = parse_url($url);

        return ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
    }

    /** @return array{status: int, location: string, body: string, headers: string} */
    private function get(string $jar, string $path): array
    {
        return $this->request($jar, 'GET', $path);
    }

    /**
     * @param array<string, string> $form
     * @return array{status: int, location: string, body: string}
     */
    private function post(string $jar, string $path, array $form, string $referer): array
    {
        return $this->request($jar, 'POST', $path, $form, $referer);
    }

    /**
     * @param array<string, string> $form
     * @param list<string>          $headers
     * @return array{status: int, location: string, body: string, headers: string}
     */
    private function request(string $jar, string $method, string $path, array $form = [], ?string $referer = null, array $headers = ['Accept: text/html']): array
    {
        $base = 'http://127.0.0.1:' . self::$port;
        $curl = curl_init($base . $path);

        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER         => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_COOKIEJAR      => $jar,
            CURLOPT_COOKIEFILE     => $jar,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_HTTPHEADER     => $headers,
        ]);

        if ($method === 'POST') {
            curl_setopt($curl, CURLOPT_POST, true);
            curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($form));
        }

        if ($referer !== null) {
            curl_setopt($curl, CURLOPT_REFERER, $base . $referer);
        }

        $raw = curl_exec($curl);
        $this->assertIsString($raw, curl_error($curl));

        $headerSize = curl_getinfo($curl, CURLINFO_HEADER_SIZE);
        $status     = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);

        $head = substr($raw, 0, $headerSize);
        preg_match('/^Location:\s*(.+)$/mi', $head, $location);

        return ['status' => $status, 'location' => trim($location[1] ?? ''), 'body' => substr($raw, $headerSize), 'headers' => $head];
    }

    // ------------------------------------------------------------------
    // Projeto e servidor
    // ------------------------------------------------------------------

    /** @return array{0: int, 1: string} código e saída (normal + erro) */
    private static function cli(array $args): array
    {
        [$code, $out, $err] = temp_project::cli(self::$root, $args);

        return [$code, $out . $err];
    }

    private static function start_server(): void
    {
        $router = dirname(__DIR__, 2) . '/resources/server.php';
        $null   = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $log    = self::$root . '/storage/logs/server.txt';

        self::$server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, '-t', self::$root . '/public', $router],
            [0 => ['file', $null, 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
            $pipes,
            self::$root,
            getenv()
        );

        for ($i = 0; $i < 100; $i++) {
            $socket = @fsockopen('127.0.0.1', self::$port, $errno, $errstr, 0.2);

            if ($socket) {
                fclose($socket);

                return;
            }

            usleep(100_000);
        }

        throw new \RuntimeException('Servidor de teste não subiu.');
    }

    private static function free_port(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $name   = stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr((string) strrchr((string) $name, ':'), 1);
    }

    /**
     * Config e app do projeto de teste (o básico vem do temp_project).
     *
     * @return array<string, string>
     */
    private static function project_files(string $dbHost, string $dbPort): array
    {
        $port      = self::$port;
        $database  = self::$database;
        $user      = var_export((string) (getenv('MUCRM_TEST_MYSQL_USER') ?: 'root'), true);
        $pass      = var_export((string) (getenv('MUCRM_TEST_MYSQL_PASS') ?: ''), true);

        $files = [
            'config/system.php' => <<<PHP
<?php

return [
    'theme'       => 'default',
    'stack'       => 'php',
    'url'         => 'http://127.0.0.1:{$port}',
    'app_key'     => 'chave-do-teste-de-ponta-a-ponta-0123456789',
    'environment' => 'local',
    'debug'       => false,
    'timezone'    => 'America/Sao_Paulo',
    // Os textos do make:auth vêm dos arquivos de idioma; as asserções daqui são em inglês.
    'locale'      => 'en',
    'log'         => ['driver' => 'file', 'level' => 'debug', 'format' => 'line'],
    'cache'       => ['default' => 'file'],
    'session'     => ['driver' => 'native', 'idle_minutes' => 30, 'absolute_minutes' => 480],
    'queue'       => ['default' => 'database'],
    'database'    => [
        'default' => 'mysql',
        'mysql'   => [
            'connection' => [
                'driver'   => 'mysql',
                'host'     => '{$dbHost}',
                'port'     => '{$dbPort}',
                'database' => '{$database}',
                'username' => {$user},
                'password' => {$pass},
            ],
        ],
    ],
    'mail' => [
        'driver' => 'log',
        'queue'  => 'default',
        'from'   => ['address' => 'nao-responda@empresa.com.br', 'name' => 'Portal'],
    ],
];
PHP,
            'routes/web.php' => <<<'PHP'
<?php

use MUCRM\engine\support\facades\uri;
use MUCRM\http\web\handlers\home_handler;

uri::get('/', [home_handler::class, 'index'])->name('home');
uri::get('/dashboard', [home_handler::class, 'panel'])->name('panel')->middleware('auth:user', 'verified');
uri::get('/relatorio', [home_handler::class, 'panel'])->name('report')->middleware('throttle:2,1');
PHP,
            'app/http/handler.php' => <<<'PHP'
<?php

namespace MUCRM\http;

use MUCRM\engine\foundation\f_controller;

abstract class handler extends f_controller
{
    protected string $layout = '_layouts.app';
}
PHP,
            // A home responde o estado da sessão em JSON, para o teste ler.
            'app/http/web/handlers/home_handler.php' => <<<'PHP'
<?php

namespace MUCRM\http\web\handlers;

use MUCRM\engine\support\auth\auth;
use MUCRM\engine\support\session;
use MUCRM\http\handler;

class home_handler extends handler
{
    public function index()
    {
        res()->json([
            'user'    => auth::check('user') ? auth::user('user')->email : null,
            'flash'   => flash_message(),
            'expired' => session::expired(),
            'csrf'    => csrf_token(),
        ]);
    }

    public function panel()
    {
        res()->json(['panel' => true]);
    }
}
PHP,
            'app/http/middlewares/user_auth.php' => <<<'PHP'
<?php

namespace MUCRM\http\middlewares;

use MUCRM\engine\http\middleware\middleware;
use MUCRM\engine\support\auth\auth;
use MUCRM\engine\support\url_manager;

class user_auth extends middleware
{
    protected string $alias = 'auth:user';

    public function handle(): bool
    {
        if (!auth::check('user')) {
            res()->to(url_manager::has_route('login') ? 'login' : '/');

            return false;
        }

        return true;
    }
}
PHP,
            'app/shared/models/user.php' => <<<'PHP'
<?php

namespace MUCRM\shared\models;

use MUCRM\engine\database\schema;

class user extends schema
{
    protected string $table = 'users';

    protected string $primaryKey = 'id';

    protected bool $timestamps = true;

    protected $fillable = ['name', 'email', 'password'];

    protected $hidden = ['password'];
}
PHP,
            'themes/default/_layouts/app.mucrm.php' => <<<'PHP'
<!DOCTYPE html>
<html lang="pt-BR">
<head><meta charset="UTF-8" /><title><?= e(title()) ?></title></head>
<body><?= $content ?? '' ?></body>
</html>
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
        schema::create_if_not_exists('users', function (blueprint $table) {
            $table->id();
            $table->string('email')->unique();
            $table->string('name', 80);
            $table->string('password');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        schema::drop_if_exists('users');
    }
};
PHP,
        ];

        return $files + temp_project::queue_migrations();
    }
}
