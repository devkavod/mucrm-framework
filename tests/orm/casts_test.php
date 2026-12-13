<?php

namespace MUCRM\Tests\orm;

use MUCRM\engine\eloquent\container;
use MUCRM\engine\eloquent\model;
use MUCRM\Tests\support\fake_pdo;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Casts do model: decimal sem float e o valor que vai para o banco (json, bool, data).
 */
class casts_test extends TestCase
{
    public static function drivers(): array
    {
        return ['mysql' => ['mysql'], 'sqlsrv' => ['sqlsrv'], 'pgsql' => ['pgsql']];
    }

    public static function decimals(): array
    {
        return [
            'completa casas'          => ['1234.5', 2, '1234.50'],
            'arredonda para cima'     => ['0.125', 2, '0.13'],
            'arredonda para baixo'    => ['0.124', 2, '0.12'],
            'vai um até o inteiro'    => ['9.995', 2, '10.00'],
            'vai um cria dígito'      => ['999.999', 2, '1000.00'],
            'negativo'                => ['-1.005', 2, '-1.01'],
            'menos zero'              => ['-0.001', 2, '0.00'],
            'sem casas arredonda'     => ['12.5', 0, '13'],
            'sem casas exato'         => ['12', 0, '12'],
            'mantém casas sem argumento' => ['1234.50', null, '1234.50'],
            'zeros à esquerda'        => ['007.50', null, '7.50'],
            'só fração'               => ['.5', 2, '0.50'],
            'sinal de mais'           => ['+3.1', 2, '3.10'],
            'inteiro do PHP'          => [5, 2, '5.00'],
            'float exato'             => [10.1, null, '10.1'],
            'float arredondado'       => [99.99, 1, '100.0'],
            'soma que erra em float'  => [0.1 + 0.2, 2, '0.30'],
            'float meio exato'        => [1.005, 2, '1.01'],
            'notação científica'      => ['1e3', 2, '1000.00'],
            'texto qualquer'          => ['abc', 2, 'abc'],
            'espaços'                 => ['  42.1 ', 2, '42.10'],
        ];
    }

    protected function tearDown(): void
    {
        model::strict_mode(false);
    }

    #[DataProvider('decimals')]
    public function test_decimal_string(mixed $input, ?int $places, string $expected): void
    {
        $this->assertSame($expected, cast_invoice::decimal_string($input, $places));
    }

    public function test_decimal_cast_never_returns_float(): void
    {
        $invoice = new cast_invoice(['total' => 0.1 + 0.2, 'rate' => '1.5']);

        $this->assertSame('0.30', $invoice->total);
        $this->assertSame('1.5', $invoice->rate, 'decimal sem casas mantém o que veio.');
        $this->assertSame(2.5, (new cast_invoice(['weight' => '2.5']))->weight, 'float continua float.');
    }

    #[DataProvider('drivers')]
    public function test_decimal_round_trip_keeps_bank_value(string $driver): void
    {
        $pdo = $this->seed($driver);

        $invoice = new cast_invoice(['total' => '1234.5']);
        $invoice->save();

        $this->assertSame('1234.50', $this->raw($pdo, 'total'), 'Grava o texto, não o float.');

        $loaded = cast_invoice::find($invoice->id);
        $this->assertSame('1234.50', $loaded->total);
        $this->assertFalse($loaded->is_dirty(), 'O valor lido não fica sujo.');

        // Valor igual com outro formato não muda o total gravado.
        $loaded->total = '1234.500';
        $this->assertSame('1234.50', $loaded->total);
        $this->assertFalse($loaded->is_dirty());
    }

    #[DataProvider('drivers')]
    public function test_json_cast_is_saved_as_json(string $driver): void
    {
        $pdo = $this->seed($driver);

        $invoice = new cast_invoice(['meta' => ['cliente' => 'Acme', 'itens' => [1, 2], 'obs' => 'São Paulo/SP']]);
        $invoice->save();

        $this->assertSame('{"cliente":"Acme","itens":[1,2],"obs":"São Paulo/SP"}', $this->raw($pdo, 'meta'));
        $this->assertSame(['cliente' => 'Acme', 'itens' => [1, 2], 'obs' => 'São Paulo/SP'], cast_invoice::find($invoice->id)->meta);

        // Atualização também grava JSON.
        $loaded       = cast_invoice::find($invoice->id);
        $loaded->meta = ['cliente' => 'Beta'];
        $loaded->save();
        $this->assertSame('{"cliente":"Beta"}', $this->raw($pdo, 'meta'));
    }

    #[DataProvider('drivers')]
    public function test_bool_cast_is_saved_as_zero_or_one(string $driver): void
    {
        $pdo = $this->seed($driver);

        $invoice = new cast_invoice(['paid' => false]);
        $invoice->save();
        $this->assertSame('0', (string) $this->raw($pdo, 'paid'), 'false não pode virar texto vazio.');
        $this->assertFalse(cast_invoice::find($invoice->id)->paid);

        $invoice->paid = true;
        $invoice->save();
        $this->assertSame('1', (string) $this->raw($pdo, 'paid'));
        $this->assertTrue(cast_invoice::find($invoice->id)->paid);
    }

    #[DataProvider('drivers')]
    public function test_dates_are_saved_in_iso_format(string $driver): void
    {
        $pdo = $this->seed($driver);

        $invoice = new cast_invoice(['due_at' => '2026-03-04 05:06:07']);
        $invoice->save();
        $this->assertSame('2026-03-04T05:06:07', $this->raw($pdo, 'due_at'));

        // DateTimeImmutable (sem __toString) também grava.
        $other = new cast_invoice([]);
        $other->force_fill(['issued_on' => new \DateTimeImmutable('2026-12-31 23:59:00')]);
        $other->save();
        $this->assertSame('2026-12-31T23:59:00', $this->raw($pdo, 'issued_on'));
    }

    private function seed(string $driver): fake_pdo
    {
        $pdo = new fake_pdo($driver);
        container::set('db', $pdo);

        $pdo->exec('CREATE TABLE cast_invoices (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            total TEXT, rate TEXT, weight TEXT, meta TEXT, paid INTEGER, due_at TEXT, issued_on TEXT
        )');

        return $pdo;
    }

    private function raw(fake_pdo $pdo, string $column): mixed
    {
        return $pdo->query("SELECT {$column} FROM cast_invoices ORDER BY id DESC LIMIT 1")->fetchColumn();
    }
}

class cast_invoice extends model
{
    protected string $table = 'cast_invoices';
    protected bool $timestamps = false;
    protected $fillable = ['total', 'rate', 'weight', 'meta', 'paid', 'due_at'];
    protected $casts = [
        'total'  => 'decimal:2',
        'rate'   => 'decimal',
        'weight' => 'float',
        'meta'   => 'json',
        'paid'   => 'bool',
        'due_at' => 'datetime',
    ];
}
