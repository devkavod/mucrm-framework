<?php

namespace MUCRM\Tests\console;

use MUCRM\engine\auth\permissions;
use MUCRM\engine\console\{application, permission_list_command};

class permission_list_test extends console_case
{
    private ?string $appPermissions = null;

    protected function setUp(): void
    {
        parent::setUp();

        // O app/permissions.php da raiz de testes pode existir: guarda e devolve no fim.
        $path                 = base_path('app/permissions.php');
        $this->appPermissions = is_file($path) ? (string) file_get_contents($path) : null;

        $this->put('app/permissions.php', <<<'PHP'
<?php
return [
    '*'                => fn (object $user) => null,
    'admin.access'     => fn (object $user) => true,
    'catalog.view'     => fn (?object $user) => true,
    'pl_shop.order.refund' => fn (object $user) => false,
];
PHP);

        $this->put('app/modules/pl_shop/permissions.php', <<<'PHP'
<?php
return [
    '*'            => fn (object $user) => null,
    'product.edit' => fn (object $user, \Some\Models\product $product) => true,
    'order.refund' => fn (object $user) => true,
];
PHP);

        permissions::flush();
    }

    protected function tearDown(): void
    {
        if ($this->appPermissions !== null) {
            file_put_contents(base_path('app/permissions.php'), $this->appPermissions);
        }

        permissions::flush();
        parent::tearDown();
    }

    /** @return array{0: int, 1: string} */
    private function list(string ...$args): array
    {
        return $this->run_command(permission_list_command::class, 'permission:list', ...$args);
    }

    public function test_lists_every_permission_with_its_file(): void
    {
        [$code, $output] = $this->list();
        $lines           = explode("\n", $output);

        $this->assertSame(0, $code, $output);
        $this->assertMatchesRegularExpression('/^PERMISSÃO\s+RECEBE\s+ARQUIVO$/', $lines[0]);
        $this->assertMatchesRegularExpression('/^\*\s+antes de todas\s+app\/permissions\.php$/', $lines[1]);
        $this->assertMatchesRegularExpression('/^admin\.access\s+usuário\s+app\/permissions\.php$/', $lines[2]);
        $this->assertMatchesRegularExpression('/^catalog\.view\s+visitante ou usuário\s+app\/permissions\.php$/', $lines[3]);
        $this->assertMatchesRegularExpression('/^pl_shop\.\*\s+antes de pl_shop\.\*\s+app\/modules\/pl_shop\/permissions\.php$/', $lines[4]);
        $this->assertMatchesRegularExpression('/^pl_shop\.order\.refund\s+usuário\s+app\/permissions\.php \(substitui app\/modules\/pl_shop\/permissions\.php\)$/', $lines[5]);
        $this->assertMatchesRegularExpression('/^pl_shop\.product\.edit\s+usuário \+ product\s+app\/modules\/pl_shop\/permissions\.php$/', $lines[6]);
        $this->assertSame('6 permissões.', end($lines));
    }

    public function test_filter_by_name(): void
    {
        [, $output] = $this->list('--name=pl_shop.*');
        $this->assertStringContainsString('pl_shop.product.edit', $output);
        $this->assertStringNotContainsString('admin.access', $output);
        $this->assertStringEndsWith('3 permissões.', $output);

        [, $output] = $this->list('--name=nada');
        $this->assertSame('Nenhuma permissão encontrada.', $output);

        $this->assertSame(1, $this->list('--force')[0]);
        $this->assertTrue((new application())->has('permission:list'));
    }
}
