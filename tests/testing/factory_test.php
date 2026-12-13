<?php

namespace MUCRM\Tests\testing;

use MUCRM\engine\database\connection;
use MUCRM\engine\database\factories\factory;
use MUCRM\engine\database\factories\fake;
use MUCRM\engine\eloquent\container;
use MUCRM\engine\eloquent\model;
use MUCRM\engine\support\validation\brazil;
use MUCRM\Tests\support\fake_pdo;
use PHPUnit\Framework\TestCase;

/**
 * Factories de model e os dados falsos (fake), num SQLite em memória.
 */
class factory_test extends TestCase
{
    private fake_pdo $pdo;

    protected function setUp(): void
    {
        $this->pdo = new fake_pdo('mysql');
        $this->pdo->exec('CREATE TABLE ft_customers (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, cnpj TEXT, email TEXT, active INTEGER, segment TEXT, created_at TEXT NULL, updated_at TEXT NULL)');
        $this->pdo->exec('CREATE TABLE ft_invoices (id INTEGER PRIMARY KEY AUTOINCREMENT, customer_id INTEGER NOT NULL, number TEXT, total TEXT, label TEXT, created_at TEXT NULL, updated_at TEXT NULL)');
        container::set('db', connection::swap_for_test($this->pdo));
        model::flush_model_cache();
    }

    protected function tearDown(): void
    {
        connection::flush();
        model::flush_model_cache();
    }

    // ─── fake ────────────────────────────────────────────────────────────────

    public function test_cnpj_and_cpf_have_valid_check_digits(): void
    {
        $fake = new fake();

        for ($i = 0; $i < 200; $i++) {
            $cnpj = $fake->cnpj();
            $this->assertMatchesRegularExpression('~^\d{2}\.\d{3}\.\d{3}/0001-\d{2}$~', $cnpj);
            $this->assertTrue(brazil::is_cnpj($cnpj), $cnpj);

            $cpf = $fake->cpf();
            $this->assertMatchesRegularExpression('~^\d{3}\.\d{3}\.\d{3}-\d{2}$~', $cpf);
            $this->assertTrue(brazil::is_cpf($cpf), $cpf);
        }

        $this->assertMatchesRegularExpression('/^\d{14}$/', $fake->cnpj(false));
        $this->assertMatchesRegularExpression('/^\d{11}$/', $fake->cpf(false));
        $this->assertTrue(brazil::is_cnpj($fake->cnpj(false)));
        $this->assertTrue(brazil::is_cpf($fake->cpf(false)));
    }

    public function test_phone_cep_and_address_pass_the_brazilian_rules(): void
    {
        $fake = new fake();

        for ($i = 0; $i < 100; $i++) {
            $this->assertTrue(brazil::is_phone($phone = $fake->phone()), $phone);
            $this->assertTrue(brazil::is_cep($cep = $fake->cep()), $cep);
        }

        $this->assertMatchesRegularExpression('/^[A-Z]{2}$/', $fake->state());
        $this->assertMatchesRegularExpression('/, \d+$/', $fake->street_address());
        $this->assertNotSame('', $fake->city());
    }

    public function test_emails_never_repeat_and_use_a_reserved_domain(): void
    {
        $emails = [];

        // Duas instâncias (duas factories): o contador é do processo.
        foreach ([new fake(1), new fake(1)] as $fake) {
            for ($i = 0; $i < 50; $i++) {
                $emails[] = $fake->email('Ana Souza');
            }
        }

        $this->assertCount(100, array_unique($emails));

        foreach ($emails as $email) {
            $this->assertMatchesRegularExpression('/^ana\.souza\.\d+@example\.com$/', $email);
            $this->assertNotFalse(filter_var($email, FILTER_VALIDATE_EMAIL));
        }

        $this->assertMatchesRegularExpression('/^joao\.conceicao\.\d+@example\.com$/', (new fake())->email('João Conceição'));
    }

    public function test_seed_repeats_the_same_values(): void
    {
        $first  = new fake(2026);
        $second = new fake(2026);

        for ($i = 0; $i < 20; $i++) {
            $this->assertSame($first->company(), $second->company());
            $this->assertSame($first->cnpj(), $second->cnpj());
            $this->assertSame($first->decimal(1, 99), $second->decimal(1, 99));
        }

        $this->assertNotSame((new fake(1))->digits(20), (new fake(2))->digits(20));
    }

    public function test_seeded_generator_covers_the_range(): void
    {
        $fake  = new fake(7);
        $faces = [];

        for ($i = 0; $i < 600; $i++) {
            $faces[$fake->number(1, 6)] = true;

            $date = $fake->date('2020-01-01', '2026-12-31');
            $this->assertGreaterThanOrEqual('2020-01-01', $date);
            $this->assertLessThanOrEqual('2026-12-31', $date);
        }

        ksort($faces);
        $this->assertSame([1, 2, 3, 4, 5, 6], array_keys($faces), 'todas as faces aparecem');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $fake->uuid());
        $this->assertSame(5, $fake->number(5, 5));
        $this->assertContains($fake->number(9, 3), range(3, 9), 'limites trocados também valem');
        $this->assertNotSame((new fake(0))->digits(12), (new fake(1))->digits(12));
    }

    public function test_numbers_decimals_dates_and_uuid(): void
    {
        $fake = new fake();

        for ($i = 0; $i < 100; $i++) {
            $value = $fake->decimal(10, 20);
            $this->assertMatchesRegularExpression('/^\d+\.\d{2}$/', $value);
            $this->assertGreaterThanOrEqual(10, (float) $value);
            $this->assertLessThanOrEqual(20, (float) $value);

            $number = $fake->number(3, 5);
            $this->assertContains($number, [3, 4, 5]);

            $date = $fake->date_time('2026-01-01 00:00:00', '2026-01-31 23:59:59');
            $this->assertMatchesRegularExpression('/^2026-01-\d{2} \d{2}:\d{2}:\d{2}$/', $date);
        }

        $this->assertMatchesRegularExpression('/^\d+\.\d{3}$/', $fake->decimal(0, 1, 3));
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $fake->date());
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $fake->uuid());
        $this->assertTrue($fake->boolean(100));
        $this->assertFalse($fake->boolean(0));
        $this->assertStringEndsWith('.', $fake->sentence(4));
        $this->assertCount(4, explode(' ', rtrim($fake->sentence(4), '.')));
        $this->assertSame('x', $fake->element(['x']));
    }

    public function test_invalid_fake_calls_explain_the_problem(): void
    {
        $fake = new fake();

        try {
            $fake->element([]);
            $this->fail('lista vazia');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('lista com itens', $e->getMessage());
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Intervalo de datas inválido');
        $fake->date_time('now', '-1 year');
    }

    // ─── factory ─────────────────────────────────────────────────────────────

    public function test_make_builds_without_saving_and_create_saves(): void
    {
        $made = ft_customer::factory()->make();

        $this->assertInstanceOf(ft_customer::class, $made);
        $this->assertFalse($made->exists);
        $this->assertTrue(brazil::is_cnpj($made->cnpj));
        $this->assertSame(0, $this->rows('ft_customers'));

        $created = ft_customer::factory()->create();

        $this->assertTrue($created->exists);
        $this->assertNotNull($created->id);
        $this->assertSame(1, $this->rows('ft_customers'));
        $this->assertSame($created->name, $this->pdo->query('SELECT name FROM ft_customers')->fetchColumn());
    }

    public function test_count_returns_a_list_and_the_original_factory_does_not_change(): void
    {
        $factory = ft_customer::factory();
        $ten     = $factory->count(10)->create();

        $this->assertIsList($ten);
        $this->assertCount(10, $ten);
        $this->assertSame(10, $this->rows('ft_customers'));
        $this->assertCount(10, array_unique(array_map(fn ($c) => $c->email, $ten)));

        // A factory de origem continua sendo de um registro só.
        $this->assertInstanceOf(ft_customer::class, $factory->make());
        $this->assertSame([], $factory->count(0)->create());
        $this->assertCount(3, ft_customer::factory(3)->make(), 'factory(3) é o mesmo que count(3)');
    }

    public function test_states_sequence_and_fixed_attributes(): void
    {
        $inactive = ft_customer::factory()->inactive()->make();
        $this->assertSame(0, (int) $inactive->active);

        $retail = ft_customer::factory()
            ->state(['segment' => 'varejo'])
            ->state(fn (array $attributes) => ['name' => strtoupper($attributes['name'])])
            ->make(['email' => 'compras@padariasol.example.com']);

        $this->assertSame('varejo', $retail->segment);
        $this->assertSame(strtoupper($retail->name), $retail->name);
        $this->assertSame('compras@padariasol.example.com', $retail->email);

        $list = ft_customer::factory()->count(5)->sequence(['segment' => 'varejo'], ['segment' => 'atacado'])->make();
        $this->assertSame(['varejo', 'atacado', 'varejo', 'atacado', 'varejo'], array_map(fn ($c) => $c->segment, $list));

        // O que é passado no make/create vale mais que estado e sequência.
        $fixed = ft_customer::factory()->inactive()->sequence(['segment' => 'atacado'])->make(['active' => 1, 'segment' => 'governo']);
        $this->assertSame(1, (int) $fixed->active);
        $this->assertSame('governo', $fixed->segment);
    }

    public function test_raw_returns_only_the_attributes(): void
    {
        $one = ft_customer::factory()->raw(['segment' => 'varejo']);

        $this->assertSame(['name', 'cnpj', 'email', 'active', 'segment'], array_keys($one));
        $this->assertSame('varejo', $one['segment']);

        $rows = ft_customer::factory()->count(2)->raw();
        $this->assertCount(2, $rows);
        $this->assertSame(0, $this->rows('ft_customers'));
    }

    public function test_related_factory_and_computed_values(): void
    {
        $invoice = ft_invoice::factory()->create();

        $this->assertSame(1, $this->rows('ft_customers'), 'a fatura criou o cliente');
        $customerId = (int) $this->pdo->query('SELECT id FROM ft_customers')->fetchColumn();
        $this->assertSame($customerId, (int) $invoice->customer_id);
        $this->assertSame('Fatura ' . $invoice->number . ' de R$ ' . $invoice->total, $invoice->label);

        // Cliente já existente: a chave passada no create vale, sem criar outro.
        ft_invoice::factory()->count(3)->create(['customer_id' => $customerId]);
        $this->assertSame(1, $this->rows('ft_customers'));
        $this->assertSame(4, $this->rows('ft_invoices'));
    }

    public function test_after_making_and_after_creating(): void
    {
        $seen = [];

        $customers = ft_customer::factory()
            ->count(2)
            ->after_making(function (ft_customer $customer) use (&$seen) {
                $seen[] = 'montou:' . ($customer->exists ? 'gravado' : 'novo');
            })
            ->after_creating(function (ft_customer $customer) use (&$seen) {
                $seen[] = 'gravou:' . $customer->id;
                ft_invoice::factory()->create(['customer_id' => $customer->id]);
            })
            ->create();

        $this->assertSame(['montou:novo', 'gravou:' . $customers[0]->id, 'montou:novo', 'gravou:' . $customers[1]->id], $seen);
        $this->assertSame(2, $this->rows('ft_invoices'));
    }

    public function test_factory_without_model_or_not_found_explains(): void
    {
        try {
            ft_broken_factory::new()->make();
            $this->fail('factory sem $model');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('defina protected string $model', $e->getMessage());
        }

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Crie com: php mucrm make:factory ft_lonely');
        ft_lonely::factory();
    }

    public function test_factory_is_found_by_the_model_name(): void
    {
        $dir = base_path('database/factories');
        is_dir($dir) || mkdir($dir, 0777, true);
        file_put_contents($dir . '/ft_supplier_factory.php', <<<'PHP'
<?php

namespace MUCRM\database\factories;

use MUCRM\engine\database\factories\factory;

class ft_supplier_factory extends factory
{
    protected string $model = \MUCRM\Tests\testing\ft_supplier::class;

    public function definition(): array
    {
        return ['name' => 'Fornecedor ' . $this->fake->company()];
    }
}
PHP);

        try {
            $made = ft_supplier::factory()->make();

            $this->assertInstanceOf(ft_supplier::class, $made);
            $this->assertStringStartsWith('Fornecedor ', $made->name);
        } finally {
            @unlink($dir . '/ft_supplier_factory.php');
            @rmdir($dir);
            @rmdir(dirname($dir));
        }
    }

    private function rows(string $table): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM {$table}")->fetchColumn();
    }
}

class ft_customer extends model
{
    protected string $table = 'ft_customers';

    protected $fillable = ['name'];

    protected static ?string $factory = ft_customer_factory::class;
}

class ft_invoice extends model
{
    protected string $table = 'ft_invoices';

    protected static ?string $factory = ft_invoice_factory::class;
}

class ft_lonely extends model
{
    protected string $table = 'ft_lonely';
}

class ft_supplier extends model
{
    protected string $table = 'ft_suppliers';
}

class ft_customer_factory extends factory
{
    protected string $model = ft_customer::class;

    public function definition(): array
    {
        return [
            'name'    => $this->fake->company(),
            'cnpj'    => $this->fake->cnpj(),
            'email'   => $this->fake->email(),
            'active'  => 1,
            'segment' => null,
        ];
    }

    public function inactive(): static
    {
        return $this->state(['active' => 0]);
    }
}

class ft_invoice_factory extends factory
{
    protected string $model = ft_invoice::class;

    public function definition(): array
    {
        return [
            'customer_id' => ft_customer::factory(),
            'number'      => 'NF-' . $this->fake->digits(6),
            'total'       => $this->fake->decimal(50, 900),
            'label'       => fn (array $invoice) => 'Fatura ' . $invoice['number'] . ' de R$ ' . $invoice['total'],
        ];
    }
}

class ft_broken_factory extends factory
{
    public function definition(): array
    {
        return [];
    }
}
