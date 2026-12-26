<?php

namespace MUCRM\Tests\support;

use MUCRM\engine\support\request_context;
use MUCRM\engine\support\translator;
use MUCRM\engine\support\uploaded_file;
use MUCRM\engine\support\validation\brazil;
use MUCRM\engine\support\validation\result;
use MUCRM\engine\support\validation\rule;
use MUCRM\engine\support\validator;
use PHPUnit\Framework\TestCase;

/** Regra do app: código de centro de custo no formato CC-0000. */
final class vt_cost_center implements rule
{
    public static int $calls = 0;

    public function passes(mixed $value, string $attribute, array $data): bool
    {
        self::$calls++;

        return is_string($value) && preg_match('/^CC-\d{4}$/', $value) === 1;
    }

    public function message(): string
    {
        return 'O campo :attribute precisa ser um centro de custo (CC-0000).';
    }
}

/**
 * Validator: regras condicionais, comparação, formato, arquivo, documentos do
 * Brasil, regras do app, resultado sem estático e compatibilidade com o formato antigo.
 */
class validator_test extends TestCase
{
    private static string $dir;

    public static function setUpBeforeClass(): void
    {
        self::$dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mucrm_validator_' . bin2hex(random_bytes(4));
        mkdir(self::$dir);

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";
        file_put_contents(self::$dir . '/contract.pdf', $pdf);
        // 5 MB + 1 byte: passa do max_kb:5120.
        file_put_contents(self::$dir . '/big.pdf', $pdf . str_repeat('0', 5 * 1024 * 1024 + 1 - strlen($pdf)));
        // Exatamente 5 MB: ainda passa.
        file_put_contents(self::$dir . '/limit.pdf', $pdf . str_repeat('0', 5 * 1024 * 1024 - strlen($pdf)));
        file_put_contents(self::$dir . '/fake.pdf', "<?php echo 'invadido';\n");
        file_put_contents(self::$dir . '/logo.svg', '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"></svg>');
        file_put_contents(self::$dir . '/clients.csv', "name,document\nMercado Sol,11222333000181\n");

        foreach ([[400, 300, 'photo.png'], [1920, 1080, 'banner.png'], [100, 100, 'icon.png']] as [$w, $h, $name]) {
            $image = imagecreatetruecolor($w, $h);
            imagepng($image, self::$dir . '/' . $name);
        }

        $jpg = imagecreatetruecolor(50, 40);
        imagejpeg($jpg, self::$dir . '/photo.jpg');
    }

    public static function tearDownAfterClass(): void
    {
        foreach (glob(self::$dir . '/*') ?: [] as $file) {
            unlink($file);
        }

        rmdir(self::$dir);
    }

    protected function setUp(): void
    {
        translator::flush();
        translator::set_locale('pt_BR');
        translator::set_fallback('pt_BR');
        validator::flush_extensions();
        validator::flush_errors();
        $_SESSION = [];
        $_FILES   = [];
    }

    protected function tearDown(): void
    {
        validator::flush_extensions();
        validator::flush_errors();
        request_context::end();
        translator::flush();
        $_SESSION = [];
        $_FILES   = [];
    }

    private function file(string $name): uploaded_file
    {
        return uploaded_file::from_path(self::$dir . '/' . $name);
    }

    /** Erros de validar um campo só. */
    private function errors_for(mixed $value, string|array $rules, array $extra = []): array
    {
        return validator::validate(['field' => $value] + $extra, ['field' => $rules])->errors();
    }

    private function passes(mixed $value, string|array $rules, array $extra = []): bool
    {
        return $this->errors_for($value, $rules, $extra) === [];
    }

    // ------------------------------------------------------------------
    // Pronto quando (empresa-grande.md, item 10)
    // ------------------------------------------------------------------

    public function test_enterprise_customer_form(): void
    {
        validator::extend('cost_center', fn ($value) => is_string($value) && str_starts_with($value, 'CC-'), 'O campo :attribute deve começar com CC-.');

        $rules = [
            'type'        => 'required|in:pf,pj',
            'document'    => 'required_if:type,pj|cnpj',
            'contract'    => 'required_if:type,pj|file|mimes:pdf|max_kb:5120',
            'cost_center' => ['required', 'cost_center'],
        ];
        $attributes = ['document' => 'CNPJ', 'contract' => 'Contrato', 'cost_center' => 'Centro de custo'];

        // PF: sem CNPJ e sem contrato, passa.
        $pf = validator::validate(['type' => 'pf', 'document' => '', 'cost_center' => 'CC-10'], $rules, [], $attributes);
        $this->assertTrue($pf->passes(), json_encode($pf->errors()));

        // PJ sem nada: CNPJ e contrato obrigatórios; regra do app falha com a sua mensagem.
        $pj = validator::validate(['type' => 'pj', 'cost_center' => 'X'], $rules, [], $attributes);
        $this->assertSame([
            'document'    => 'O campo CNPJ é obrigatório quando Type for pj.',
            'contract'    => 'O campo Contrato é obrigatório quando Type for pj.',
            'cost_center' => 'O campo Centro de custo deve começar com CC-.',
        ], $pj->errors());

        // PJ com CNPJ alfanumérico válido e PDF de até 5 MB: passa.
        $ok = validator::validate(
            ['type' => 'pj', 'document' => '12.ABC.345/01DE-35', 'contract' => $this->file('limit.pdf'), 'cost_center' => 'CC-1'],
            $rules,
            [],
            $attributes
        );
        $this->assertTrue($ok->passes(), json_encode($ok->errors()));

        // PJ com CNPJ errado, PDF grande e um .php com nome .pdf.
        $big = validator::validate(['type' => 'pj', 'document' => '11.222.333/0001-82', 'contract' => $this->file('big.pdf'), 'cost_center' => 'CC-1'], $rules, [], $attributes);
        $this->assertSame('O CNPJ informado no campo CNPJ não é válido.', $big->first('document'));
        $this->assertSame('O arquivo do campo Contrato passou do limite de 5120 KB.', $big->first('contract'));

        $fake = validator::validate(['type' => 'pj', 'document' => '11222333000181', 'contract' => $this->file('fake.pdf'), 'cost_center' => 'CC-1'], $rules, [], $attributes);
        $this->assertSame(['contract' => 'O arquivo do campo Contrato deve ser do tipo: pdf.'], $fake->errors());
    }

    // ------------------------------------------------------------------
    // Condicionais
    // ------------------------------------------------------------------

    public function test_required_if_and_unless(): void
    {
        $rules = ['document' => 'required_if:type,pj,mei|cnpj'];

        $this->assertTrue(validator::validate(['type' => 'pf'], $rules)->passes());
        $this->assertTrue(validator::validate(['type' => 'pf', 'document' => '   '], $rules)->passes());
        $this->assertSame('O campo Document é obrigatório quando Type for pj, mei.', validator::validate(['type' => 'mei'], $rules)->first());
        // Preenchido em PF: as outras regras valem.
        $this->assertTrue(validator::validate(['type' => 'pf', 'document' => '123'], $rules)->has('document'));

        $unless = ['cpf' => 'required_unless:type,pj|cpf'];
        $this->assertTrue(validator::validate(['type' => 'pj'], $unless)->passes());
        $this->assertSame('O campo Cpf é obrigatório, a não ser que Type seja pj.', validator::validate(['type' => 'pf'], $unless)->first());
        $this->assertTrue(validator::validate(['type' => 'pf', 'cpf' => '529.982.247-25'], $unless)->passes());
    }

    public function test_required_if_with_boolean_and_null(): void
    {
        $rules = ['reason' => 'required_if:blocked,true'];

        $this->assertFalse(validator::validate(['blocked' => true], $rules)->passes());
        $this->assertFalse(validator::validate(['blocked' => '1'], ['reason' => 'required_if:blocked,1'])->passes());
        $this->assertTrue(validator::validate(['blocked' => false], $rules)->passes());
        $this->assertFalse(validator::validate(['blocked' => false], ['reason' => 'required_if:blocked,false'])->passes());

        // 'null' casa com o outro campo vazio ou ausente.
        $this->assertFalse(validator::validate([], ['email' => 'required_if:phone,null'])->passes());
        $this->assertTrue(validator::validate(['phone' => '11987654321'], ['email' => 'required_if:phone,null'])->passes());
        // Outro campo em lista nunca casa.
        $this->assertTrue(validator::validate(['type' => ['pj']], ['document' => 'required_if:type,pj'])->passes());
    }

    public function test_required_with_and_without(): void
    {
        $with = ['phone_area' => 'required_with:phone,mobile|digits:2'];

        $this->assertTrue(validator::validate([], $with)->passes());
        $this->assertSame('O campo Phone area é obrigatório quando Phone, Mobile for preenchido.', validator::validate(['mobile' => '98765'], $with)->first());
        $this->assertSame('O campo Phone area deve ter exatamente 2 dígitos.', validator::validate(['phone' => '3456', 'phone_area' => '011'], $with)->first());

        $without = ['email' => 'required_without:phone|email', 'phone' => 'required_without:email|phone_br'];
        $this->assertSame(['email', 'phone'], array_keys(validator::validate([], $without)->errors()));
        $this->assertTrue(validator::validate(['email' => 'financeiro@empresa.com.br'], $without)->passes());
        $this->assertTrue(validator::validate(['phone' => '(11) 3456-7890'], $without)->passes());
    }

    public function test_prohibited_rules(): void
    {
        $rules = ['state_registration' => 'prohibited_if:type,pf|digits_between:8,14'];

        $this->assertSame('O campo State registration deve ficar vazio quando Type for pf.', validator::validate(['type' => 'pf', 'state_registration' => '12345678'], $rules)->first());
        $this->assertTrue(validator::validate(['type' => 'pf', 'state_registration' => ''], $rules)->passes());
        $this->assertTrue(validator::validate(['type' => 'pj', 'state_registration' => '12345678'], $rules)->passes());
        $this->assertTrue(validator::validate(['type' => 'pj', 'state_registration' => '1'], $rules)->has('state_registration'));

        $this->assertFalse(validator::validate(['role' => 'admin'], ['role' => 'prohibited'])->passes());
        $this->assertTrue(validator::validate([], ['role' => 'prohibited'])->passes());
    }

    public function test_sometimes_only_validates_present_fields(): void
    {
        $rules = ['email' => 'sometimes|required|email'];

        $this->assertTrue(validator::validate([], $rules)->passes());
        $this->assertFalse(validator::validate(['email' => ''], $rules)->passes());
        $this->assertFalse(validator::validate(['email' => 'x'], $rules)->passes());
        $this->assertTrue(validator::validate(['email' => 'rh@empresa.com'], $rules)->passes());
        // null presente conta como presente.
        $this->assertFalse(validator::validate(['email' => null], $rules)->passes());
    }

    public function test_conditional_rule_without_values_throws(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        validator::validate(['type' => 'pj'], ['document' => 'required_if:type']);
    }

    // ------------------------------------------------------------------
    // Comparação
    // ------------------------------------------------------------------

    public function test_confirmed_same_and_different(): void
    {
        $this->assertTrue(validator::validate(['password' => 's3nh@', 'password_confirmation' => 's3nh@'], ['password' => 'confirmed'])->passes());
        $this->assertSame('O campo Password não confere com a confirmação.', validator::validate(['password' => 's3nh@', 'password_confirmation' => 's3nha'], ['password' => 'confirmed'])->first());
        $this->assertFalse(validator::validate(['password' => 's3nh@'], ['password' => 'confirmed'])->passes());

        $this->assertTrue(validator::validate(['email' => 'a@b.com', 'email_again' => 'a@b.com'], ['email_again' => 'same:email'])->passes());
        $this->assertTrue(validator::validate(['qty' => 10, 'qty_check' => '10'], ['qty_check' => 'same:qty'])->passes());
        $this->assertSame('O campo Email again deve ser igual ao campo Email.', validator::validate(['email' => 'a@b.com', 'email_again' => 'b@b.com'], ['email_again' => 'same:email'])->first());

        $this->assertTrue(validator::validate(['old' => 'a', 'new' => 'b'], ['new' => 'different:old'])->passes());
        $this->assertSame('O campo New deve ser diferente do campo Old.', validator::validate(['old' => 'a', 'new' => 'a'], ['new' => 'different:old'])->first());
    }

    public function test_dates_against_other_field_and_fixed_date(): void
    {
        $rules = ['ends_at' => 'required|date|after:starts_at'];

        $this->assertTrue(validator::validate(['starts_at' => '2026-03-01', 'ends_at' => '2026-03-02'], $rules)->passes());
        $this->assertSame('O campo Ends at deve ser uma data posterior a Starts at.', validator::validate(['starts_at' => '2026-03-01', 'ends_at' => '2026-03-01'], $rules)->first());
        $this->assertTrue(validator::validate(['starts_at' => '2026-03-01', 'ends_at' => '2026-03-01'], ['ends_at' => 'after_or_equal:starts_at'])->passes());
        // Outro campo inválido: falha.
        $this->assertFalse(validator::validate(['starts_at' => 'ontem?', 'ends_at' => '2026-03-01'], $rules)->passes());

        $this->assertTrue($this->passes('2026-01-01', 'before:2026-12-31'));
        $this->assertFalse($this->passes('2026-12-31', 'before:2026-12-31'));
        $this->assertTrue($this->passes('2026-12-31', 'before_or_equal:2026-12-31'));
        $this->assertSame(['field' => 'O campo Field deve ser uma data anterior a 2026-12-31.'], $this->errors_for('2027-01-01', 'before:2026-12-31'));

        $this->assertTrue($this->passes(date('Y-m-d', strtotime('+1 day')), 'after:today'));
        $this->assertTrue($this->passes(date('Y-m-d'), 'after_or_equal:today'));
        $this->assertFalse($this->passes(date('Y-m-d', strtotime('-1 day')), 'after_or_equal:today'));
        $this->assertTrue($this->passes(new \DateTimeImmutable('+2 days'), 'after:tomorrow'));
        $this->assertFalse($this->passes('não é data', 'after:today'));
        $this->assertFalse($this->passes(['2026-01-01'], 'after:2025-01-01'));
    }

    public function test_dates_use_the_field_date_format(): void
    {
        $rules = [
            'starts_at' => 'required|date_format:d/m/Y',
            'ends_at'   => 'required|date_format:d/m/Y|after:starts_at|before_or_equal:31/12/2026',
        ];

        // strtotime leria 02/03 como 3 de fevereiro; o date_format lê como 2 de março.
        $this->assertTrue(validator::validate(['starts_at' => '01/03/2026', 'ends_at' => '02/03/2026'], $rules)->passes());
        $this->assertTrue(validator::validate(['starts_at' => '12/01/2026', 'ends_at' => '01/02/2026'], $rules)->passes());
        $this->assertFalse(validator::validate(['starts_at' => '01/02/2026', 'ends_at' => '12/01/2026'], $rules)->passes());
        $this->assertSame(
            'O campo Ends at deve ser uma data igual ou anterior a 31/12/2026.',
            validator::validate(['starts_at' => '01/03/2026', 'ends_at' => '01/01/2027'], $rules)->first('ends_at')
        );
        $this->assertSame(
            'O campo Ends at deve ser uma data no formato d/m/Y.',
            validator::validate(['starts_at' => '01/03/2026', 'ends_at' => '2026-03-05'], $rules)->first('ends_at')
        );
    }

    public function test_numeric_comparison_is_exact(): void
    {
        $this->assertTrue($this->passes('10.10', 'gt:10.09'));
        $this->assertFalse($this->passes('10.10', 'gt:10.1'));
        $this->assertTrue($this->passes('0.30', 'gte:0.3'));
        $this->assertTrue($this->passes('0.30', 'lte:0.3'));
        $this->assertFalse($this->passes('0.30', 'lt:0.3'));
        $this->assertTrue($this->passes('100.01', 'gt:100.009'));
        $this->assertTrue($this->passes('-1', 'lt:0'));
        $this->assertTrue($this->passes('-0.00', 'gte:0'));
        $this->assertTrue($this->passes('-10', 'lt:-9.99'));
        $this->assertTrue($this->passes('0012.50', 'gt:12.4999999999999999999'));
        $this->assertTrue($this->passes('99999999999999999999.01', 'gt:99999999999999999999'));
        $this->assertTrue($this->passes(5, 'gt:4'));
        $this->assertTrue($this->passes(5.5, 'lt:5.6'));
        $this->assertTrue($this->passes('1e3', 'gt:999'));
        $this->assertFalse($this->passes('abc', 'gt:0'));
        $this->assertFalse($this->passes(true, 'gt:0'));
        $this->assertFalse($this->passes('10', 'gt:abc'));

        $rules = ['discount' => 'numeric|gte:0|lt:total'];
        $this->assertTrue(validator::validate(['discount' => '99.99', 'total' => '100.00'], $rules)->passes());
        $this->assertSame('O campo Discount deve ser menor que Total.', validator::validate(['discount' => '100', 'total' => '100.00'], $rules)->first());
        $this->assertSame('O campo Discount deve ser maior ou igual a 0.', validator::validate(['discount' => '-0.01', 'total' => '100'], $rules)->first());
    }

    // ------------------------------------------------------------------
    // Formato
    // ------------------------------------------------------------------

    public function test_regex_in_text_and_list_form(): void
    {
        $this->assertTrue($this->passes('ABC-1234', 'regex:/^[A-Z]{3}-\d{4}$/'));
        $this->assertSame(['field' => 'O formato do campo Field é inválido.'], $this->errors_for('abc', 'regex:/^[A-Z]+$/'));
        // Vírgula no parâmetro: o texto inteiro é a regex.
        $this->assertTrue($this->passes('AAA', 'required|regex:/^A{2,3}$/'));
        // | na regex: precisa da lista.
        $this->assertTrue($this->passes('NF', ['required', 'regex:/^(NF|NFS)$/']));
        $this->assertTrue($this->passes('NFS', ['required', 'regex:/^(NF|NFS)$/']));
        $this->assertFalse($this->passes('CTE', ['required', 'regex:/^(NF|NFS)$/']));
        // : na regex.
        $this->assertTrue($this->passes('10:30', 'regex:/^\d{2}:\d{2}$/'));

        $this->assertTrue($this->passes('cliente', 'not_regex:/[<>]/'));
        $this->assertFalse($this->passes('<script>', 'not_regex:/[<>]/'));
        $this->assertFalse($this->passes(['a'], 'regex:/a/'));
        $this->assertFalse($this->passes(['a'], 'not_regex:/a/'));
        $this->assertTrue($this->passes(123, 'regex:/^\d+$/'));
    }

    public function test_invalid_regex_throws(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Expressão regular inválida');

        $this->passes('x', 'regex:/[a-/');
    }

    public function test_uuid_ip_json_digits(): void
    {
        $this->assertTrue($this->passes('9b2f8c3e-1d4a-4f6b-8e9c-0a1b2c3d4e5f', 'uuid'));
        $this->assertTrue($this->passes('9B2F8C3E-1D4A-7F6B-8E9C-0A1B2C3D4E5F', 'uuid'));
        $this->assertFalse($this->passes('9b2f8c3e1d4a4f6b8e9c0a1b2c3d4e5f', 'uuid'));
        $this->assertFalse($this->passes('9b2f8c3e-1d4a-4f6b-8e9c-0a1b2c3d4e5g', 'uuid'));

        $this->assertTrue($this->passes('203.0.113.10', 'ip'));
        $this->assertTrue($this->passes('2001:db8::1', 'ip'));
        $this->assertTrue($this->passes('203.0.113.10', 'ipv4'));
        $this->assertFalse($this->passes('2001:db8::1', 'ipv4'));
        $this->assertTrue($this->passes('2001:db8::1', 'ipv6'));
        $this->assertFalse($this->passes('203.0.113.10', 'ipv6'));
        $this->assertFalse($this->passes('999.1.1.1', 'ip'));

        $this->assertTrue($this->passes('{"items":[1,2]}', 'json'));
        $this->assertTrue($this->passes('"texto"', 'json'));
        $this->assertFalse($this->passes('{items:1}', 'json'));
        $this->assertFalse($this->passes(['a' => 1], 'json'));

        $this->assertTrue($this->passes('01310100', 'digits:8'));
        $this->assertTrue($this->passes(12345678, 'digits:8'));
        $this->assertFalse($this->passes('0131010', 'digits:8'));
        $this->assertFalse($this->passes('01310-100', 'digits:8'));
        $this->assertFalse($this->passes('1234567.', 'digits:8'));
        $this->assertFalse($this->passes(-1234567, 'digits:8'));
    }

    public function test_date_format_is_strict(): void
    {
        $this->assertTrue($this->passes('28/02/2026', 'date_format:d/m/Y'));
        $this->assertFalse($this->passes('31/02/2026', 'date_format:d/m/Y'));
        $this->assertFalse($this->passes('2026-02-28', 'date_format:d/m/Y'));
        $this->assertFalse($this->passes('28/02/2026 10:00', 'date_format:d/m/Y'));
        $this->assertTrue($this->passes('2026-02-28 23:59:59', 'date_format:Y-m-d H:i:s'));
        $this->assertFalse($this->passes('2026-02-28 24:00:00', 'date_format:Y-m-d H:i:s'));
        $this->assertTrue($this->passes('10:30', 'date_format:H:i'));
        $this->assertFalse($this->passes(20260228, 'date_format:Ymd'));
    }

    public function test_legacy_rules_reject_arrays_without_warnings(): void
    {
        foreach (['min:2', 'max:10', 'alpha', 'alphanumeric', 'email', 'url', 'date', 'in:a,b', 'integer', 'numeric'] as $rule) {
            $this->assertFalse($this->passes(['a', 'b'], $rule), $rule);
        }

        // in compara como texto: true não passa por 'pf'.
        $this->assertFalse($this->passes(true, 'in:pf,pj'));
        $this->assertTrue($this->passes(1, 'in:1,2'));
        $this->assertFalse($this->passes(true, 'integer'));
    }

    // ------------------------------------------------------------------
    // Arquivo
    // ------------------------------------------------------------------

    public function test_file_rules_read_the_content(): void
    {
        $this->assertTrue($this->passes($this->file('contract.pdf'), 'file|mimes:pdf'));
        $this->assertTrue($this->passes($this->file('contract.pdf'), 'mimetypes:application/pdf'));
        $this->assertFalse($this->passes($this->file('fake.pdf'), 'mimes:pdf'));
        $this->assertTrue($this->passes($this->file('fake.pdf'), 'file'));
        $this->assertFalse($this->passes('contract.pdf', 'file'));
        $this->assertFalse($this->passes(null, 'file'));

        $this->assertTrue($this->passes($this->file('photo.png'), 'image'));
        $this->assertTrue($this->passes($this->file('photo.jpg'), 'image|mimes:jpg,png'));
        $this->assertTrue($this->passes($this->file('photo.jpg'), 'mimes:jpeg'));
        $this->assertFalse($this->passes($this->file('logo.svg'), 'image'));
        $this->assertFalse($this->passes($this->file('contract.pdf'), 'image'));
        $this->assertSame(['field' => 'O arquivo do campo Field deve ser do tipo: png, webp.'], $this->errors_for($this->file('photo.jpg'), 'mimes:png,webp'));

        $this->assertTrue($this->passes($this->file('clients.csv'), 'mimes:csv'));
        $this->assertTrue($this->passes($this->file('limit.pdf'), 'max_kb:5120'));
        $this->assertFalse($this->passes($this->file('big.pdf'), 'max_kb:5120'));
    }

    public function test_image_dimensions(): void
    {
        $photo = $this->file('photo.png');   // 400x300

        $this->assertTrue($this->passes($photo, 'dimensions:min_width=400,max_width=400,min_height=300,max_height=300'));
        $this->assertTrue($this->passes($photo, 'dimensions:width=400,height=300'));
        $this->assertTrue($this->passes($photo, 'dimensions:ratio=4/3'));
        $this->assertFalse($this->passes($photo, 'dimensions:ratio=16/9'));
        $this->assertFalse($this->passes($photo, 'dimensions:min_width=401'));
        $this->assertFalse($this->passes($photo, 'dimensions:max_height=299'));
        $this->assertTrue($this->passes($this->file('banner.png'), 'dimensions:ratio=16/9'));
        $this->assertTrue($this->passes($this->file('icon.png'), 'dimensions:ratio=1'));
        $this->assertFalse($this->passes($this->file('contract.pdf'), 'dimensions:min_width=1'));
        $this->assertSame(['field' => 'A imagem do campo Field não tem as dimensões permitidas.'], $this->errors_for($photo, 'dimensions:width=10'));
    }

    public function test_file_rule_mistakes_throw(): void
    {
        try {
            $this->passes($this->file('contract.pdf'), 'mimes:exe');
            $this->fail('mimes com extensão desconhecida deveria falhar');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('[exe]', $e->getMessage());
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->passes($this->file('photo.png'), 'dimensions:depth=3');
    }

    public function test_upload_that_did_not_come_from_http_is_not_a_file(): void
    {
        // Entrada de $_FILES apontando para um arquivo do servidor (não veio de upload):
        // is_uploaded_file() recusa, a regra também.
        $entry = ['name' => 'contract.pdf', 'type' => 'application/pdf', 'tmp_name' => self::$dir . '/contract.pdf', 'error' => UPLOAD_ERR_OK, 'size' => 100];

        $this->assertFalse($this->passes(new uploaded_file($entry), 'file'));
        $this->assertFalse($this->passes($entry, 'file'));
        $this->assertFalse($this->passes(['error' => UPLOAD_ERR_INI_SIZE, 'tmp_name' => ''], 'file'));
    }

    public function test_request_puts_uploaded_files_in_the_data(): void
    {
        $_FILES = [
            'contract' => ['name' => 'c.pdf', 'type' => 'application/pdf', 'tmp_name' => '', 'error' => UPLOAD_ERR_INI_SIZE, 'size' => 0],
            'missing'  => ['name' => '', 'type' => '', 'tmp_name' => '', 'error' => UPLOAD_ERR_NO_FILE, 'size' => 0],
            'photos'   => [
                'name'     => ['a.png', 'b.png'],
                'type'     => ['image/png', 'image/png'],
                'tmp_name' => ['', ''],
                'error'    => [UPLOAD_ERR_OK, UPLOAD_ERR_PARTIAL],
                'size'     => [10, 10],
            ],
        ];

        $request = request();
        $method  = new \ReflectionMethod($request, 'validation_data');
        $data    = $method->invoke($request, ['contract' => 'required|file', 'missing' => 'nullable|file', 'photos.*' => 'image']);

        $this->assertInstanceOf(uploaded_file::class, $data['contract']);
        $this->assertArrayNotHasKey('missing', $data);
        $this->assertCount(1, $data['photos']);

        // Upload maior que o upload_max_filesize: a mensagem é a do arquivo, não "obrigatório".
        $result = validator::validate($data, ['contract' => 'required|file', 'missing' => 'nullable|file']);
        $this->assertSame(['contract' => 'O campo Contract deve ser um arquivo enviado.'], $result->errors());
    }

    public function test_star_in_the_other_field_is_the_same_item(): void
    {
        $data = ['periods' => [
            ['start' => '2026-01-01', 'end' => '2026-01-31', 'kind' => 'a', 'note' => ''],
            ['start' => '2026-03-01', 'end' => '2026-02-01', 'kind' => 'b', 'note' => ''],
        ]];

        $errors = validator::validate($data, [
            'periods.*.end'  => 'required|after:periods.*.start',
            'periods.*.note' => 'required_if:periods.*.kind,b',
        ])->errors();

        $this->assertSame(['periods.1.end', 'periods.1.note'], array_keys($errors));

        $data   = ['orders' => [['items' => [['min' => 1, 'max' => 5], ['min' => 9, 'max' => 5]]], ['items' => [['min' => 6, 'max' => 5]]]]];
        $errors = validator::validate($data, ['orders.*.items.*.max' => 'gte:orders.*.items.*.min'])->errors();
        $this->assertSame(['orders.0.items.1.max', 'orders.1.items.0.max'], array_keys($errors));

        $data   = ['contacts' => [['email' => 'a@b.c', 'phone' => ''], ['email' => '', 'phone' => '']]];
        $errors = validator::validate($data, ['contacts.*.phone' => 'required_with:contacts.*.email'])->errors();
        $this->assertSame(['contacts.0.phone'], array_keys($errors));
    }

    public function test_between_with_decimals(): void
    {
        $passes = static fn (string $value, string $rule): bool => validator::validate(['v' => $value], ['v' => $rule])->passes();

        $this->assertTrue($passes('0.75', 'between:0.5,1.5'));
        $this->assertFalse($passes('0.4', 'between:0.5,1.5'));
        $this->assertFalse($passes('1.51', 'between:0.5,1.5'));
        $this->assertTrue($passes('10', 'between:1,10'));
        $this->assertFalse($passes('11', 'between:1,10'));
        $this->assertTrue($passes('-2', 'between:-5,-1'));
    }

    public function test_check_returns_the_field_of_a_nested_rule(): void
    {
        $input    = new \ReflectionProperty(\MUCRM\engine\support\request::class, 'data');
        $original = $input->getValue(request());

        try {
            $input->setValue(request(), ['items' => [['price' => 10]], 'address' => ['city' => 'Recife'], 'admin' => 1]);

            $this->assertSame(
                ['items' => [['price' => 10]], 'address' => ['city' => 'Recife']],
                request()->check(['items.*.price' => 'required|numeric', 'address.city' => 'required'])
            );
        } finally {
            $input->setValue(request(), $original);
        }
    }

    public function test_request_check_accepts_attributes_and_list_rules(): void
    {
        $input    = new \ReflectionProperty(\MUCRM\engine\support\request::class, 'data');
        $original = $input->getValue(request());

        try {
            $input->setValue(request(), ['type' => 'pj', 'document' => '11.222.333/0001-81', 'code' => 'NF']);

            $validated = request()->check(
                ['type' => 'required|in:pf,pj', 'document' => 'required_if:type,pj|cnpj', 'code' => ['required', 'regex:/^(NF|NFS)$/']],
                [],
                ['document' => 'CNPJ']
            );

            $this->assertSame(['type' => 'pj', 'document' => '11.222.333/0001-81', 'code' => 'NF'], $validated);

            $passes = new \ReflectionMethod(request(), 'passes');
            $input->setValue(request(), ['type' => 'pj', 'document' => '1']);
            $this->assertFalse($passes->invoke(request(), ['document' => 'required_if:type,pj|cnpj'], [], ['document' => 'CNPJ']));
            $this->assertSame('O CNPJ informado no campo CNPJ não é válido.', $_SESSION['__flash_errors']['document']);
        } finally {
            $input->setValue(request(), $original);
        }
    }

    // ------------------------------------------------------------------
    // Brasil
    // ------------------------------------------------------------------

    public function test_cpf(): void
    {
        foreach (['529.982.247-25', '52998224725', '111.444.777-35', ' 111.444.777-35 '] as $cpf) {
            $this->assertTrue($this->passes($cpf, 'cpf'), $cpf);
        }

        foreach (['529.982.247-24', '111.111.111-11', '00000000000', '5299822472', '529982247250', 'abc.982.247-25', '529/982/247-25', ''] as $cpf) {
            $this->assertFalse($this->passes($cpf, 'cpf'), $cpf);
        }

        // Inteiro perde o zero da frente: só texto.
        $this->assertFalse($this->passes(52998224725, 'cpf'));
        $this->assertSame(['field' => 'O CPF informado no campo Field não é válido.'], $this->errors_for('123', 'cpf'));
    }

    public function test_cnpj_numeric_and_alphanumeric(): void
    {
        foreach (['11.222.333/0001-81', '11222333000181', '12.ABC.345/01DE-35', '12ABC34501DE35', '12.abc.345/01de-35'] as $cnpj) {
            $this->assertTrue($this->passes($cnpj, 'cnpj'), $cnpj);
        }

        foreach (['11.222.333/0001-82', '12.ABC.345/01DE-36', '12.ABC.345/01DE-3A', '00.000.000/0000-00', '11111111111111', '1122233300018', '11.222.333/0001-8!', ''] as $cnpj) {
            $this->assertFalse($this->passes($cnpj, 'cnpj'), $cnpj);
        }

        // Cada caractere vale ASCII - 48: trocar uma letra muda o dígito.
        $this->assertFalse(brazil::is_cnpj('12ABD34501DE35'));
    }

    public function test_cnpj_check_digits_match_reference_calculation(): void
    {
        // Gera 200 CNPJs alfanuméricos e confere contra um cálculo independente.
        mt_srand(2026);
        $chars = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';

        for ($n = 0; $n < 200; $n++) {
            $base = '';

            for ($i = 0; $i < 12; $i++) {
                $base .= $chars[mt_rand(0, 35)];
            }

            $dv1 = $this->reference_dv($base, [5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2]);
            $dv2 = $this->reference_dv($base . $dv1, [6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2]);

            $this->assertTrue(brazil::is_cnpj($base . $dv1 . $dv2), $base . $dv1 . $dv2);
            $this->assertFalse(brazil::is_cnpj($base . $dv1 . (($dv2 + 1) % 10)), 'dv2 errado');
        }
    }

    private function reference_dv(string $chars, array $weights): int
    {
        $sum = 0;

        foreach (str_split($chars) as $i => $char) {
            $sum += (ord($char) - 48) * $weights[$i];
        }

        return $sum % 11 < 2 ? 0 : 11 - $sum % 11;
    }

    public function test_cep_phone_and_cpf_cnpj(): void
    {
        foreach (['01310-100', '01310100', ' 01310-100 '] as $cep) {
            $this->assertTrue($this->passes($cep, 'cep'), $cep);
        }

        foreach (['01310-10', '0131-0100', '00000-000', 'abcde-fgh', '01.310-100'] as $cep) {
            $this->assertFalse($this->passes($cep, 'cep'), $cep);
        }

        foreach (['(11) 98765-4321', '11987654321', '+55 11 98765-4321', '5511987654321', '(11) 3456-7890', '1134567890', '55 99876-5432', '(55) 3222-1100'] as $phone) {
            $this->assertTrue($this->passes($phone, 'phone_br'), $phone);
        }

        foreach (['98765-4321', '(01) 98765-4321', '(10) 98765-4321', '(11) 88765-4321', '(11) 1456-7890', '(11) 9456-789', '+1 212 555 0100', '11 98765-4321 ramal 2', ''] as $phone) {
            $this->assertFalse($this->passes($phone, 'phone_br'), $phone);
        }

        $this->assertTrue($this->passes('529.982.247-25', 'cpf_cnpj'));
        $this->assertTrue($this->passes('12.ABC.345/01DE-35', 'cpf_cnpj'));
        $this->assertFalse($this->passes('529.982.247-24', 'cpf_cnpj'));
        $this->assertSame('11987654321', brazil::digits('(11) 98765-4321'));
    }

    // ------------------------------------------------------------------
    // Regras do app
    // ------------------------------------------------------------------

    public function test_rule_object_and_closure(): void
    {
        vt_cost_center::$calls = 0;

        $result = validator::validate(
            ['center' => 'CC-12', 'budget' => '5000', 'approver' => 'ana'],
            [
                'center'   => ['required', new vt_cost_center()],
                'budget'   => ['required', fn ($value, $attribute, $data) => $value <= 1000 ? true : "O campo {$attribute} passou do teto."],
                'approver' => ['required', fn ($value) => $value !== 'ana'],
            ],
            [],
            ['center' => 'Centro de custo']
        );

        $this->assertSame([
            'center'   => 'O campo Centro de custo precisa ser um centro de custo (CC-0000).',
            'budget'   => 'O campo budget passou do teto.',
            'approver' => 'O campo Approver contém um erro de validação.',
        ], $result->errors());
        $this->assertSame(1, vt_cost_center::$calls);

        // Uma regra só, sem lista; closure sem retorno (null) passa.
        $this->assertTrue(validator::validate(['center' => 'CC-1234'], ['center' => new vt_cost_center()])->passes());
        $this->assertTrue(validator::validate(['x' => 1], ['x' => function () {
        }])->passes());

        // Mensagem do formulário vence a da regra (chave pelo nome curto da classe).
        $custom = validator::validate(['center' => 'x'], ['center' => [new vt_cost_center()]], ['center.vt_cost_center' => 'Centro inválido.']);
        $this->assertSame('Centro inválido.', $custom->first());
    }

    public function test_extend_registers_named_rule_with_params(): void
    {
        validator::extend('multiple_of', function ($value, $attribute, $data, $params) {
            return is_numeric($value) && (int) $value % (int) $params[0] === 0;
        }, 'O campo :attribute deve ser múltiplo de :p0.');

        $this->assertTrue(validator::validate(['boxes' => '24'], ['boxes' => 'required|multiple_of:12'])->passes());
        $this->assertSame('O campo Boxes deve ser múltiplo de 12.', validator::validate(['boxes' => '25'], ['boxes' => 'multiple_of:12'])->first());

        // Texto devolvido pela função vence a mensagem registrada.
        validator::extend('ncm', fn ($value) => preg_match('/^\d{8}$/', (string) $value) === 1 ? true : 'NCM precisa de 8 dígitos.');
        $this->assertSame('NCM precisa de 8 dígitos.', validator::validate(['ncm' => '1234'], ['ncm' => 'ncm'])->first());

        // Sem mensagem: a padrão.
        validator::extend('never', fn () => false);
        $this->assertSame('O campo Code contém um erro de validação.', validator::validate(['code' => 'a'], ['code' => 'never'])->first());

        validator::flush_extensions();
        $this->expectException(\InvalidArgumentException::class);
        validator::validate(['boxes' => '24'], ['boxes' => 'multiple_of:12']);
    }

    public function test_unknown_rule_and_bad_names_throw(): void
    {
        try {
            validator::validate(['name' => 'Ana'], ['name' => 'required|requird']);
            $this->fail('regra desconhecida deveria falhar');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('Regra de validação desconhecida: [requird].', $e->getMessage());
        }

        try {
            validator::extend('Bad-Name', fn () => true);
            $this->fail('nome inválido deveria falhar');
        } catch (\InvalidArgumentException) {
        }

        $this->expectException(\InvalidArgumentException::class);
        validator::validate(['name' => 'Ana'], ['name' => [123]]);
    }

    // ------------------------------------------------------------------
    // Resultado, listas e mensagens
    // ------------------------------------------------------------------

    public function test_result_has_no_shared_state(): void
    {
        $first  = validator::validate(['email' => 'x'], ['email' => 'email']);
        $second = validator::validate(['email' => 'ok@empresa.com'], ['email' => 'email']);

        $this->assertInstanceOf(result::class, $first);
        $this->assertTrue($first->fails());
        $this->assertTrue($first->has('email'));
        $this->assertFalse($first->has('name'));
        $this->assertNotNull($first->first());
        $this->assertTrue($second->passes());
        $this->assertNull($second->first());
        $this->assertSame([], $second->errors());
        // validate() não toca na sessão.
        $this->assertArrayNotHasKey('__flash_errors', $_SESSION);
    }

    public function test_validated_returns_the_top_level_keys_with_rules(): void
    {
        $result = validator::validate(
            ['name' => 'Ana', 'role' => 'admin', 'items' => [['price' => '10']], 'notes' => null],
            ['name' => 'required', 'items.*.price' => 'numeric', 'notes' => 'nullable|string', 'absent' => 'nullable']
        );

        $this->assertSame(['name' => 'Ana', 'items' => [['price' => '10']], 'notes' => null], $result->validated());
    }

    public function test_nested_lists_and_attribute_names(): void
    {
        $data = [
            'items' => [
                ['sku' => 'MESA-01', 'qty' => '2', 'unit_price' => '150.00'],
                ['sku' => '', 'qty' => '0', 'unit_price' => '-1'],
                ['sku' => 'CAD-02', 'qty' => 'x', 'unit_price' => '89.90'],
            ],
            'address' => ['zip' => '01310-100', 'city' => ''],
        ];

        $result = validator::validate($data, [
            'items'              => 'required|array',
            'items.*.sku'        => 'required|max:20',
            'items.*.qty'        => 'required|integer|gte:1',
            'items.*.unit_price' => 'required|numeric|gt:0',
            'address.zip'        => 'required|cep',
            'address.city'       => 'required',
        ], [
            'items.*.qty.gte' => 'Item :index: quantidade mínima é :p0.',
        ], [
            'items.*.unit_price' => 'Preço unitário',
            'address.city'       => 'Cidade',
        ]);

        $this->assertSame([
            'items.1.sku'        => 'O campo Items sku é obrigatório e não pode ficar vazio.',
            'items.1.qty'        => 'Item 2: quantidade mínima é 1.',
            'items.2.qty'        => 'O campo Items qty deve ser um número inteiro.',
            'items.1.unit_price' => 'O campo Preço unitário deve ser maior que 0.',
            'address.city'       => 'O campo Cidade é obrigatório e não pode ficar vazio.',
        ], $result->errors());
    }

    public function test_list_rule_on_missing_or_wrong_type(): void
    {
        // Lista ausente: nada a validar (use required no campo pai).
        $this->assertTrue(validator::validate([], ['tags.*' => 'required|string'])->passes());
        $this->assertTrue(validator::validate(['tags' => []], ['tags.*' => 'required'])->passes());
        // Esperava lista e veio texto: o caminho literal falha.
        $this->assertSame(['tags.*'], array_keys(validator::validate(['tags' => 'a,b'], ['tags.*' => 'required'])->errors()));
        // Chave literal com ponto (formato antigo) tem prioridade.
        $this->assertTrue(validator::validate(['tags.0' => 'ok'], ['tags.0' => 'required'])->passes());
    }

    public function test_custom_message_lookup_order(): void
    {
        $messages = [
            'email.required' => 'Informe o e-mail.',
            'email'          => 'E-mail com problema: :attribute.',
            'items.*.min'    => 'Item :index muito curto (mínimo :p0).',
        ];

        $this->assertSame('Informe o e-mail.', validator::validate(['email' => ''], ['email' => 'required|email'], $messages)->first());
        $this->assertSame('E-mail com problema: Email.', validator::validate(['email' => 'x'], ['email' => 'required|email'], $messages)->first());
        $this->assertSame('Item 3 muito curto (mínimo 3).', validator::validate(['items' => ['abc', 'abcd', 'a']], ['items.*' => 'min:3'], $messages)->first());
    }

    public function test_message_placeholders_do_not_collide(): void
    {
        // :values (lista) não vira o :value + 's'.
        $result = validator::validate(['type' => 'pj'], ['doc' => 'required_if:type,pj,mei'], ['doc.required_if' => 'Obrigatório para :values (campo :other, valor :value).']);
        $this->assertSame('Obrigatório para pj, mei (campo Type, valor type).', $result->first());

        // No tradutor também (chave sem tradução volta com os marcadores trocados).
        $this->assertSame('x a b', translator::get('x :values :value', ['value' => 'b', 'values' => 'a']));
    }

    // ------------------------------------------------------------------
    // Formato antigo (make + sessão)
    // ------------------------------------------------------------------

    public function test_make_writes_session_errors_like_before(): void
    {
        $this->assertTrue(validator::make(['name' => 'Ana'], 'name', 'required|min:2'));
        $this->assertFalse(validator::make(['name' => ''], 'name', 'required|min:2'));
        $this->assertTrue(validator::make(['phone' => ''], 'phone', 'nullable|phone_br'));
        $this->assertFalse(validator::make(['sockets' => ['1', 'x']], 'sockets.*', 'integer', ['sockets.*.integer' => 'Socket :index inválido.']));
        $this->assertTrue(validator::make(['code' => 'NF'], 'code', ['required', 'regex:/^(NF|NFS)$/']));

        $this->assertSame([
            'name'      => 'O campo Name é obrigatório e não pode ficar vazio.',
            'sockets.1' => 'Socket 2 inválido.',
        ], $_SESSION['__flash_errors']);
    }

    public function test_session_errors_are_reread_on_each_request_of_a_worker(): void
    {
        request_context::start('req-1');
        $_SESSION['__flash_errors'] = ['email' => 'Erro da primeira requisição.'];

        $this->assertSame('Erro da primeira requisição.', error('email'));
        $this->assertSame(['email' => 'Erro da primeira requisição.'], validation_errors());
        $this->assertArrayNotHasKey('__flash_errors', $_SESSION);

        // Mesmo processo, próxima requisição: antes o estático devolvia o erro antigo para sempre.
        request_context::end();
        request_context::start('req-2');
        $_SESSION['__flash_errors'] = ['name' => 'Erro da segunda requisição.'];

        $this->assertSame(['name' => 'Erro da segunda requisição.'], validator::get_errors());
        $this->assertSame('Erro da segunda requisição.', validator::get_first_error());
        $this->assertNull(validator::get_first_error('email'));

        request_context::end();
        request_context::start('req-3');
        $this->assertSame([], validator::get_errors());
        $this->assertNull(validator::get_first_error());
    }

    // ------------------------------------------------------------------
    // Volume
    // ------------------------------------------------------------------

    public function test_large_import_is_validated_quickly(): void
    {
        $rows = [];

        for ($i = 0; $i < 5000; $i++) {
            $rows[] = [
                'document' => $i === 4321 ? '11.222.333/0001-82' : '11.222.333/0001-81',
                'email'    => "cliente{$i}@empresa.com.br",
                'total'    => sprintf('%d.%02d', $i, $i % 100),
                'due_at'   => '10/01/2027',
            ];
        }

        $start  = microtime(true);
        $result = validator::validate(['rows' => $rows], [
            'rows'            => 'required|array',
            'rows.*.document' => 'required|cnpj',
            'rows.*.email'    => 'required|email|max:120',
            'rows.*.total'    => 'required|numeric|gte:0',
            'rows.*.due_at'   => 'required|date_format:d/m/Y|after:01/01/2027',
        ]);
        $elapsed = microtime(true) - $start;

        $this->assertSame(['rows.4321.document'], array_keys($result->errors()));
        $this->assertLessThan(5.0, $elapsed, 'validar 20 mil campos levou demais');
    }
}
