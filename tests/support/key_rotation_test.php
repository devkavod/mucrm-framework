<?php

namespace MUCRM\Tests\support;

use MUCRM\engine\core\config;
use MUCRM\engine\eloquent\container;
use MUCRM\engine\eloquent\model;
use MUCRM\engine\queue\job;
use MUCRM\engine\queue\queue;
use MUCRM\engine\queue\queue_driver;
use MUCRM\engine\queue\worker;
use MUCRM\engine\support\app_key;
use MUCRM\engine\support\crypt;
use MUCRM\engine\support\url_signer;
use MUCRM\shared\jobs\worker_fixture\recorded_job;
use MUCRM\shared\jobs\worker_fixture\worker_probe;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../queue/fixtures/worker_jobs.php';

/**
 * Item 13: rotação da APP_KEY. Cifra e assina com a chave atual; decifra e confere com
 * a atual e as anteriores (APP_PREVIOUS_KEYS). O comando key:rotate está em
 * tests/console/key_rotate_test.php.
 *
 * O critério do item: um valor cifrado e um job assinado com a chave antiga continuam
 * válidos depois da rotação, e um valor regravado sai com a chave nova.
 */
class key_rotation_test extends TestCase
{
    private const OLD = '4be2c0ffee4be2c0ffee4be2c0ffee4be2c0ffee4be2c0ffee4be2c0ffee4be2';
    private const NEW = '9c1fbeef9c1fbeef9c1fbeef9c1fbeef9c1fbeef9c1fbeef9c1fbeef9c1fbeef';

    protected function setUp(): void
    {
        $this->keys(self::OLD);
        worker_probe::reset();
        @unlink(worker::restart_file());
    }

    protected function tearDown(): void
    {
        $this->keys('');
        @unlink(worker::restart_file());
    }

    /**
     * @param string|list<string> $previous
     */
    private function keys(string $current, string|array $previous = ''): void
    {
        config::set('system.app_key', $current);
        config::set('system.previous_keys', $previous);
    }

    /** O que key:rotate faz na configuração: nova na frente, atual para as anteriores. */
    private function rotate(string $to = self::NEW): void
    {
        $this->keys($to, implode(',', app_key::all()));
    }

    // ─── app_key ────────────────────────────────────────────────────────────

    public function test_previous_keys_from_text_or_list_in_order_without_repeats(): void
    {
        $this->keys('atual', ' antiga1 , antiga2,,antiga1, atual ,');
        $this->assertSame(['antiga1', 'antiga2'], app_key::previous());
        $this->assertSame(['atual', 'antiga1', 'antiga2'], app_key::all());

        $this->keys('atual', ['antiga2', 'antiga1', '']);
        $this->assertSame(['atual', 'antiga2', 'antiga1'], app_key::all());

        $this->keys('', 'antiga1');
        $this->assertNull(app_key::current());
        $this->assertSame(['antiga1'], app_key::all());

        config::set('system.previous_keys', null);
        $this->assertSame([], app_key::previous());
    }

    public function test_legacy_word_means_the_old_built_in_key(): void
    {
        $this->keys('atual', 'LEGACY');

        $this->assertSame([app_key::legacy()], app_key::previous());
        $this->assertStringStartsWith('base64:', app_key::legacy());
    }

    public function test_key_material_is_always_32_bytes(): void
    {
        $raw = random_bytes(32);

        $this->assertSame($raw, app_key::material('base64:' . base64_encode($raw)));
        $this->assertSame(hash('sha256', self::OLD, true), app_key::material(self::OLD));
        $this->assertSame('12345678901234567890123456789012', app_key::material('12345678901234567890123456789012'));
        $this->assertSame(32, strlen(app_key::material('curta')));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', app_key::generate());
        $this->assertNotSame(app_key::generate(), app_key::generate());

        $this->expectException(\RuntimeException::class);
        app_key::material('base64:@@@');
    }

    public function test_require_current_says_what_needed_the_key(): void
    {
        $this->keys('');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('A fila precisa da system.app_key: rode php mucrm key:generate.');
        app_key::require_current('A fila');
    }

    // ─── crypt ──────────────────────────────────────────────────────────────

    public function test_value_encrypted_with_old_key_survives_rotation_and_rewrites_with_new(): void
    {
        $old = crypt::encrypt_string('CPF 123.456.789-09');

        $this->rotate();

        $this->assertSame('CPF 123.456.789-09', crypt::decrypt_string($old));
        $this->assertFalse(crypt::is_current($old));

        $rewritten = crypt::reencrypt($old);

        $this->assertNotSame($old, $rewritten);
        $this->assertTrue(crypt::is_current($rewritten));
        $this->assertSame('CPF 123.456.789-09', crypt::decrypt_string($rewritten));
        $this->assertSame($rewritten, crypt::reencrypt($rewritten), 'já na chave atual: volta igual');

        // Tirou a antiga: o regravado continua, o antigo não abre mais.
        $this->keys(self::NEW);

        $this->assertSame('CPF 123.456.789-09', crypt::decrypt_string($rewritten));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('MAC inválido');
        crypt::decrypt_string($old);
    }

    public function test_new_values_are_encrypted_with_the_current_key_only(): void
    {
        $this->rotate();

        $payload = crypt::encrypt(['cliente' => 'Mercado Sol', 'limite' => 15000]);

        // Só com a antiga: não abre.
        $this->keys(self::OLD);
        $this->assertFalse(crypt::is_current($payload));

        try {
            crypt::decrypt($payload);
            $this->fail('a chave antiga não deveria abrir o valor novo');
        } catch (\RuntimeException) {
            $this->addToAssertionCount(1);
        }

        $this->keys(self::NEW);
        $this->assertSame(['cliente' => 'Mercado Sol', 'limite' => 15000], crypt::decrypt($payload));
    }

    public function test_three_generations_of_keys(): void
    {
        $first = crypt::encrypt_string('primeira');
        $this->rotate('chave-2');
        $second = crypt::encrypt_string('segunda');
        $this->rotate('chave-3');
        $third = crypt::encrypt_string('terceira');

        $this->assertSame(['chave-3', 'chave-2', self::OLD], app_key::all());
        $this->assertSame('primeira', crypt::decrypt_string($first));
        $this->assertSame('segunda', crypt::decrypt_string($second));
        $this->assertSame('terceira', crypt::decrypt_string($third));
    }

    public function test_tampered_payload_fails_with_every_key(): void
    {
        $payload = crypt::encrypt_string('limite 15000');
        $this->rotate();

        $data          = json_decode(base64_decode($payload), true);
        $data['value'] = base64_encode(random_bytes(16));
        $tampered      = base64_encode(json_encode($data));

        $this->assertFalse(crypt::is_current($tampered));
        $this->assertFalse(crypt::is_current('não é base64 @@'));

        $this->expectException(\RuntimeException::class);
        crypt::decrypt_string($tampered);
    }

    public function test_make_and_check_accept_previous_keys(): void
    {
        $hash = crypt::make('token-123');

        $this->rotate();

        $this->assertNotSame($hash, crypt::make('token-123'));
        $this->assertTrue(crypt::check('token-123', $hash));
        $this->assertTrue(crypt::check('token-123', crypt::make('token-123')));
        $this->assertFalse(crypt::check('token-124', $hash));
    }

    public function test_without_app_key_crypt_refuses_the_public_built_in_key(): void
    {
        // O que a versão 3.34 gravava num projeto sem chave.
        $this->keys(app_key::legacy());
        $legacy = crypt::encrypt_string('dado de 2025');

        $this->keys('');

        foreach ([static fn () => crypt::encrypt_string('x'), static fn () => crypt::decrypt_string($legacy)] as $action) {
            try {
                $action();
                $this->fail('sem app_key, a chave pública do código não pode ser usada');
            } catch (\RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }

        // Com app_key, a chave fixa só vale se estiver nas anteriores como 'legacy'.
        $this->keys(self::NEW);

        try {
            crypt::decrypt_string($legacy);
            $this->fail('a chave fixa antiga não pode valer sem estar listada');
        } catch (\RuntimeException) {
            $this->addToAssertionCount(1);
        }

        $this->keys(self::NEW, 'legacy');

        $this->assertSame('dado de 2025', crypt::decrypt_string($legacy));
        $this->assertTrue(crypt::is_current(crypt::reencrypt($legacy)));
    }

    public function test_payload_of_the_public_key_never_creates_objects(): void
    {
        $value = new \ArrayObject(['a' => 1]);

        $this->keys(app_key::legacy());
        $forged = crypt::encrypt($value);

        $this->keys(self::NEW, 'legacy');
        $this->assertInstanceOf(\__PHP_Incomplete_Class::class, crypt::decrypt($forged));

        // Com a chave do projeto, objetos continuam funcionando.
        $this->assertEquals($value, crypt::decrypt(crypt::encrypt($value)));
    }

    public function test_base64_app_key_works_like_any_other(): void
    {
        $key = 'base64:' . base64_encode(random_bytes(32));
        $this->keys($key);

        $payload = crypt::encrypt_string('nota fiscal 0042');

        $this->rotate();

        $this->assertSame('nota fiscal 0042', crypt::decrypt_string($payload));
    }

    // ─── cast encrypted ─────────────────────────────────────────────────────

    public function test_encrypted_cast_reads_old_rows_and_rewrites_with_new_key(): void
    {
        $pdo = new fake_pdo('mysql');
        container::set('db', $pdo);
        $pdo->exec('CREATE TABLE kr_employees (id INTEGER PRIMARY KEY, name TEXT, document TEXT NULL, salary TEXT NULL)');

        kr_employee::create(['name' => 'Ana', 'document' => '123.456.789-09', 'salary' => '8500.00']);
        $oldRow = $pdo->query("SELECT document, salary FROM kr_employees WHERE name = 'Ana'")->fetch(\PDO::FETCH_ASSOC);

        $this->rotate();

        $ana = kr_employee::where('name', 'Ana')->first();

        $this->assertSame('123.456.789-09', $ana->document);
        $this->assertSame('8500.00', $ana->salary);

        // Só o campo alterado é regravado (com a chave nova); o outro fica como estava.
        $ana->salary = '9200.00';
        $ana->save();

        $newRow = $pdo->query("SELECT document, salary FROM kr_employees WHERE name = 'Ana'")->fetch(\PDO::FETCH_ASSOC);

        $this->assertTrue(crypt::is_current($newRow['salary']));
        $this->assertSame($oldRow['document'], $newRow['document']);
        $this->assertFalse(crypt::is_current($newRow['document']));

        // Regravar tudo: crypt::reencrypt direto na coluna, sem passar pelo model.
        foreach ($pdo->query('SELECT id, document FROM kr_employees')->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $stmt = $pdo->prepare('UPDATE kr_employees SET document = ? WHERE id = ?');
            $stmt->execute([crypt::reencrypt($row['document']), $row['id']]);
        }

        $this->keys(self::NEW);

        $this->assertSame('123.456.789-09', kr_employee::where('name', 'Ana')->first()->document);
        $this->assertSame('9200.00', kr_employee::where('name', 'Ana')->first()->salary);
    }

    // ─── fila ───────────────────────────────────────────────────────────────

    public function test_job_signed_with_old_key_runs_after_rotation(): void
    {
        $driver = new kr_queue_driver();
        $driver->add(queue::serialize_job(new recorded_job(['name' => 'nota-antiga'])));

        $this->rotate();

        $driver->add(queue::serialize_job(new recorded_job(['name' => 'nota-nova'])));

        (new worker(null, $driver))->work(['stop_when_empty' => true, 'sleep' => 0]);

        $this->assertSame(['nota-antiga', 'nota-nova'], worker_probe::$ran);
        $this->assertSame([], $driver->failed);
    }

    public function test_job_is_signed_with_the_current_key(): void
    {
        $this->rotate();

        $payload = queue::serialize_job(new recorded_job(['name' => 'x']));
        $mac     = $payload['mac'];
        unset($payload['mac']);

        $this->assertSame(queue::sign_payload($payload, self::NEW), $mac);
        $this->assertNotSame(queue::sign_payload($payload, self::OLD), $mac);
        $this->assertTrue(queue::verify_payload($payload, $mac));
    }

    public function test_job_with_a_removed_or_unknown_key_is_refused(): void
    {
        $driver = new kr_queue_driver();
        $driver->add(queue::serialize_job(new recorded_job(['name' => 'antiga'])));

        $payload         = queue::serialize_job(new recorded_job(['name' => 'adulterada']));
        $payload['data'] = ['name' => 'outra'];
        $driver->add($payload);

        // Trocou a chave sem guardar a anterior: o job da chave antiga cai em falha.
        $this->keys(self::NEW);

        (new worker(null, $driver))->work(['stop_when_empty' => true, 'sleep' => 0]);

        $this->assertSame([], worker_probe::$ran);
        $this->assertCount(2, $driver->failed);
        $this->assertStringContainsString('Assinatura HMAC inválida', $driver->errors[0]);
    }

    // ─── URL assinada ───────────────────────────────────────────────────────

    public function test_signed_link_sent_before_rotation_still_opens(): void
    {
        $link = url_signer::sign('https://erp.empresa.com.br/pedidos/42/aprovar', 60);

        $this->rotate();

        $this->assertTrue(url_signer::valid($link));

        $fresh = url_signer::sign('https://erp.empresa.com.br/pedidos/42/aprovar', 60);
        $this->assertNotSame($link, $fresh);

        $this->keys(self::NEW);

        $this->assertSame('invalid', url_signer::check($link));
        $this->assertTrue(url_signer::valid($fresh));
    }

    // ─── reinício dos workers ───────────────────────────────────────────────

    public function test_restart_request_makes_a_running_worker_leave(): void
    {
        $this->assertFalse(worker::restart_requested_after(0.0));

        $before = microtime(true);
        usleep(1000);
        worker::request_restart();

        $this->assertTrue(worker::restart_requested_after($before));
        $this->assertFalse(worker::restart_requested_after(microtime(true) + 1));

        // Pedido antigo (antes de o worker subir) não derruba o worker novo.
        $driver = new kr_queue_driver();
        $worker = new kr_pausing_worker($driver);

        $this->assertSame('empty', $worker->work(['stop_when_empty' => true, 'sleep' => 0]));
        $this->assertSame(0, $worker->pauses);

        // Pedido durante o trabalho: sai com 'restart' na volta do laço.
        $worker->requestOnPause = true;

        $this->assertSame('restart', $worker->work(['sleep' => 1]));
        $this->assertSame(1, $worker->pauses);
    }
}

/** Model com campos cifrados (funcionário: documento e salário). */
class kr_employee extends model
{
    protected string $table = 'kr_employees';
    protected bool $timestamps = false;
    protected array $guarded = [];
    protected $casts = [
        'document' => 'encrypted',
        'salary'   => 'encrypted',
    ];
}

/** Fila em memória: guarda os jobs assinados e o que falhou. */
class kr_queue_driver implements queue_driver
{
    /** @var array<int, object> */
    public array $jobs = [];

    /** @var list<object> */
    public array $failed = [];

    /** @var list<string> */
    public array $errors = [];

    private int $next = 1;

    /** @param array<string, mixed> $payload */
    public function add(array $payload): void
    {
        $id              = $this->next++;
        $this->jobs[$id] = (object) ['id' => $id, 'queue' => 'default', 'payload' => json_encode($payload), 'attempts' => 0, 'signature' => null];
    }

    public function push(job $job, int $delay = 0): bool
    {
        $this->add(queue::serialize_job($job));

        return true;
    }

    public function reserve(?string $queueName): ?object
    {
        foreach ($this->jobs as $id => $row) {
            unset($this->jobs[$id]);
            $row->attempts++;

            return $row;
        }

        return null;
    }

    public function delete(object $jobRow): void
    {
    }

    public function release(object $jobRow, int $delaySeconds, string $error): void
    {
        $this->failed[] = $jobRow;
        $this->errors[] = $error;
    }

    public function fail(object $jobRow, string $error): bool
    {
        $this->failed[] = $jobRow;
        $this->errors[] = $error;

        return true;
    }
}

/** Worker que conta as pausas e pode pedir o reinício durante uma delas. */
class kr_pausing_worker extends worker
{
    public int $pauses = 0;

    public bool $requestOnPause = false;

    public function __construct(queue_driver $driver)
    {
        parent::__construct(null, $driver);
    }

    protected function pause(int $seconds): void
    {
        $this->pauses++;

        if ($this->requestOnPause) {
            usleep(1000);
            worker::request_restart();
        }
    }
}
