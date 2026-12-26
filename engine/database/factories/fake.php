<?php

namespace MUCRM\engine\database\factories;

/**
 * Fake data for factories and seeders, with the look of a Brazilian company: names,
 * companies, CNPJ and CPF with valid check digits, phone, postal code, amounts, and dates.
 * No third-party library.
 *
 *   $this->fake->company();        // "Mercado Bom Preço Ltda"
 *   $this->fake->cnpj();           // "11.222.333/0001-81" (passes the cnpj rule)
 *   $this->fake->decimal(10, 500); // "237.40"
 *
 * With a seed (a starting number), every run gives the same values, so a failing test fails the same way:
 *
 *   new fake(2026)
 */
final class fake
{
    private const FIRST_NAMES = [
        'Ana', 'Bruno', 'Carla', 'Daniel', 'Eduarda', 'Fernando', 'Gabriela', 'Henrique', 'Isabela',
        'João', 'Larissa', 'Marcos', 'Natália', 'Otávio', 'Paula', 'Rafael', 'Sabrina', 'Thiago',
        'Vanessa', 'Wagner', 'Juliana', 'Ricardo', 'Patrícia', 'Lucas', 'Mariana', 'Felipe',
    ];

    private const LAST_NAMES = [
        'Silva', 'Santos', 'Oliveira', 'Souza', 'Rodrigues', 'Ferreira', 'Alves', 'Pereira', 'Lima',
        'Gomes', 'Costa', 'Ribeiro', 'Martins', 'Carvalho', 'Almeida', 'Lopes', 'Barbosa', 'Rocha',
        'Dias', 'Moreira', 'Nunes', 'Cardoso', 'Teixeira', 'Mendes',
    ];

    private const COMPANY_KINDS = [
        'Mercado', 'Padaria', 'Farmácia', 'Distribuidora', 'Auto Peças', 'Papelaria', 'Construtora',
        'Transportadora', 'Clínica', 'Escritório Contábil', 'Restaurante', 'Ótica', 'Livraria',
    ];

    private const COMPANY_NAMES = [
        'Bom Preço', 'Sol', 'Central', 'São Jorge', 'Boa Vista', 'Primavera', 'Horizonte', 'Aliança',
        'Estrela', 'Nova Era', 'Santa Clara', 'Progresso', 'Vale Verde', 'Paulista', 'Ideal',
    ];

    private const COMPANY_SUFFIXES = ['Ltda', 'ME', 'S.A.', 'EIRELI', 'Ltda'];

    private const CITIES = [
        ['São Paulo', 'SP', '11'], ['Rio de Janeiro', 'RJ', '21'], ['Belo Horizonte', 'MG', '31'],
        ['Curitiba', 'PR', '41'], ['Porto Alegre', 'RS', '51'], ['Salvador', 'BA', '71'],
        ['Recife', 'PE', '81'], ['Fortaleza', 'CE', '85'], ['Goiânia', 'GO', '62'],
        ['Campinas', 'SP', '19'], ['Florianópolis', 'SC', '48'], ['Manaus', 'AM', '92'],
    ];

    private const STREETS = [
        'Rua das Flores', 'Avenida Brasil', 'Rua XV de Novembro', 'Avenida Paulista', 'Rua São Bento',
        'Rua da Consolação', 'Avenida Afonso Pena', 'Rua Sete de Setembro', 'Rua Tiradentes',
    ];

    private const WORDS = [
        'pedido', 'entrega', 'cliente', 'fatura', 'estoque', 'produto', 'nota', 'boleto', 'prazo',
        'contrato', 'orçamento', 'pagamento', 'cadastro', 'relatório', 'filial', 'compra', 'venda',
    ];

    /**
     * Current number of the generator used with a seed. It is kept only in this object, so it does
     * not affect mt_rand() in the rest of the app. null: no seed, uses random_int().
     */
    private ?int $state = null;

    /** Counter that makes the emails unique in the whole process, even between two factories. */
    private static int $unique = 0;

    public function __construct(?int $seed = null)
    {
        if ($seed !== null) {
            // Mixes the seed so that close numbers (0, 1, 2...) do not give similar values. It is never 0.
            $this->state = (($seed * 2654435761) ^ 0x9E3779B9) & 0xFFFFFFFF ?: 1;
        }
    }

    // Numbers and choices

    /** Integer between $min and $max (inclusive). */
    public function number(int $min = 0, int $max = 1000): int
    {
        return $this->int($min, $max);
    }

    /** Number with decimal places, as text, so no cents are lost. */
    public function decimal(float|int $min = 0, float|int $max = 1000, int $places = 2): string
    {
        $scale = 10 ** $places;
        $cents = $this->int((int) round($min * $scale), (int) round($max * $scale));

        return number_format($cents / $scale, $places, '.', '');
    }

    /** true with the given chance (0 to 100). */
    public function boolean(int $chanceOfTrue = 50): bool
    {
        return $this->int(1, 100) <= $chanceOfTrue;
    }

    /**
     * One item from the list.
     *
     * @template T
     * @param list<T> $items
     * @return T
     */
    public function element(array $items): mixed
    {
        if ($items === []) {
            throw new \InvalidArgumentException('fake::element() precisa de uma lista com itens.');
        }

        $items = array_values($items);

        return $items[$this->int(0, count($items) - 1)];
    }

    /** Text with this many random digits (it may start with zero). */
    public function digits(int $length): string
    {
        $digits = '';

        for ($i = 0; $i < $length; $i++) {
            $digits .= (string) $this->int(0, 9);
        }

        return $digits;
    }

    // People and companies

    /** A first name. */
    public function first_name(): string
    {
        return $this->element(self::FIRST_NAMES);
    }

    /** A last name. */
    public function last_name(): string
    {
        return $this->element(self::LAST_NAMES);
    }

    /** First and last name. */
    public function name(): string
    {
        return $this->first_name() . ' ' . $this->last_name();
    }

    /** A company name, such as "Mercado Bom Preço Ltda". */
    public function company(): string
    {
        return $this->element(self::COMPANY_KINDS) . ' ' . $this->element(self::COMPANY_NAMES)
            . ' ' . $this->element(self::COMPANY_SUFFIXES);
    }

    /**
     * An email that does not repeat in this process, on the reserved example.com
     * domain (never a real person's address).
     */
    public function email(?string $name = null): string
    {
        self::$unique++;

        $local = self::slug($name ?? $this->name(), '.');

        return ($local === '' ? 'contato' : $local) . '.' . self::$unique . '@example.com';
    }

    /** CPF with valid check digits: 123.456.789-09 (unmasked when $masked = false). */
    public function cpf(bool $masked = true): string
    {
        do {
            $base = $this->digits(9);
        } while (preg_match('/^(\d)\1{8}$/', $base));

        for ($length = 9; $length <= 10; $length++) {
            $sum = 0;

            for ($i = 0; $i < $length; $i++) {
                $sum += (int) $base[$i] * ($length + 1 - $i);
            }

            $base .= (string) (($sum * 10) % 11 % 10);
        }

        return $masked
            ? substr($base, 0, 3) . '.' . substr($base, 3, 3) . '.' . substr($base, 6, 3) . '-' . substr($base, 9)
            : $base;
    }

    /** Numeric CNPJ (head office, 0001) with valid check digits: 11.222.333/0001-81. */
    public function cnpj(bool $masked = true): string
    {
        do {
            $root = $this->digits(8);
        } while (preg_match('/^(\d)\1{7}$/', $root));

        $base    = $root . '0001';
        $weights = [6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2];

        for ($length = 12; $length <= 13; $length++) {
            $sum         = 0;
            $usedWeights = array_slice($weights, 13 - $length);

            for ($i = 0; $i < $length; $i++) {
                $sum += (int) $base[$i] * $usedWeights[$i];
            }

            $rest  = $sum % 11;
            $base .= (string) ($rest < 2 ? 0 : 11 - $rest);
        }

        return $masked
            ? substr($base, 0, 2) . '.' . substr($base, 2, 3) . '.' . substr($base, 5, 3) . '/'
                . substr($base, 8, 4) . '-' . substr($base, 12)
            : $base;
    }

    /** Mobile number with the area code of a state capital: (11) 98765-4321. */
    public function phone(): string
    {
        $ddd = $this->element(self::CITIES)[2];

        return '(' . $ddd . ') 9' . $this->digits(4) . '-' . $this->digits(4);
    }

    // Address

    /** Postal code: 01234-567. */
    public function cep(): string
    {
        return (string) $this->int(10000, 99999) . '-' . $this->digits(3);
    }

    /** Street and number. */
    public function street_address(): string
    {
        return $this->element(self::STREETS) . ', ' . $this->int(10, 2999);
    }

    /** Name of a city. */
    public function city(): string
    {
        return $this->element(self::CITIES)[0];
    }

    /** State code (UF). */
    public function state(): string
    {
        return $this->element(self::CITIES)[1];
    }

    // Text

    /** One word. */
    public function word(): string
    {
        return $this->element(self::WORDS);
    }

    /** A sentence with this many words. */
    public function sentence(int $words = 6): string
    {
        $list = [];

        for ($i = 0; $i < max(1, $words); $i++) {
            $list[] = $this->word();
        }

        return ucfirst(implode(' ', $list)) . '.';
    }

    // Dates and identifiers

    /**
     * Date and time between the two dates (text strtotime understands), as 'Y-m-d H:i:s'.
     */
    public function date_time(string $from = '-1 year', string $to = 'now'): string
    {
        $start = strtotime($from);
        $end   = strtotime($to);

        if ($start === false || $end === false || $start > $end) {
            throw new \InvalidArgumentException("Intervalo de datas inválido: [{$from}] a [{$to}].");
        }

        return date('Y-m-d H:i:s', $this->int($start, $end));
    }

    /** Date between the two dates, as 'Y-m-d'. */
    public function date(string $from = '-1 year', string $to = 'now'): string
    {
        return substr($this->date_time($from, $to), 0, 10);
    }

    /** UUID version 4. */
    public function uuid(): string
    {
        $bytes = '';

        for ($i = 0; $i < 16; $i++) {
            $bytes .= chr($this->int(0, 255));
        }

        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /** Integer between $min and $max: from random_int() or, with a seed, from next(). */
    private function int(int $min, int $max): int
    {
        if ($min > $max) {
            [$min, $max] = [$max, $min];
        }

        if ($this->state === null) {
            return random_int($min, $max);
        }

        $range = $max - $min + 1;

        // One draw has 32 bits. For a very wide range (dates in seconds, for example), join two.
        $value = $range > 0x7FFFFFFF ? (($this->next() << 30) ^ $this->next()) : $this->next();

        return $min + ($value % $range);
    }

    /** Next number of the generator with a seed (xorshift, a simple calculation on 32 bits). */
    private function next(): int
    {
        $x = (int) $this->state;
        $x ^= ($x << 13) & 0xFFFFFFFF;
        $x ^= $x >> 17;
        $x ^= ($x << 5) & 0xFFFFFFFF;

        return $this->state = $x & 0xFFFFFFFF;
    }

    /** Lowercase text without accents, with the separator in place of spaces. */
    private static function slug(string $text, string $separator): string
    {
        $ascii = strtr($text, [
            'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'é' => 'e', 'ê' => 'e', 'í' => 'i',
            'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ú' => 'u', 'ç' => 'c', 'Á' => 'a', 'É' => 'e',
            'Í' => 'i', 'Ó' => 'o', 'Ú' => 'u', 'Ç' => 'c', 'Ô' => 'o', 'Ã' => 'a',
        ]);

        return trim((string) preg_replace('/[^a-z0-9]+/', $separator, strtolower($ascii)), $separator);
    }
}
