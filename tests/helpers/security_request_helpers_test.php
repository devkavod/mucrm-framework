<?php

namespace MUCRM\Tests\helpers;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

class security_request_helpers_test extends TestCase
{
    public function test_bcrypt_and_hash_check(): void
    {
        $hash = bcrypt('senha123');

        $this->assertNotSame('senha123', $hash);
        $this->assertTrue(hash_check('senha123', $hash));
        $this->assertFalse(hash_check('errada', $hash));
        $this->assertFalse(hash_check('senha123', null));
        $this->assertFalse(hash_check('senha123', ''));
    }

    protected function setUp(): void
    {
        parent::setUp();
        \MUCRM\engine\core\config::set('system.app_key', 'chave-de-teste-helpers-0123456789abcdef');
    }

    protected function tearDown(): void
    {
        \MUCRM\engine\core\config::set('system.app_key', '');
        parent::tearDown();
    }

    public function test_encrypt_and_decrypt(): void
    {
        $payload = encrypt(['id' => 7, 'name' => 'MariaLima']);

        $this->assertIsString($payload);
        $this->assertStringNotContainsString('MariaLima', $payload);
        $this->assertSame(['id' => 7, 'name' => 'MariaLima'], decrypt($payload));
        $this->assertSame('texto', decrypt(encrypt('texto')));
    }

    public function test_decrypt_rejects_tampered_payload(): void
    {
        $this->expectException(\Throwable::class);

        decrypt('payload-invalido');
    }

    public function test_random(): void
    {
        $this->assertMatchesRegularExpression('/^[0-9a-zA-Z]{16}$/', random());
        $this->assertSame(40, strlen(random(40)));
        $this->assertNotSame(random(), random());

        $this->expectException(\InvalidArgumentException::class);
        random(0);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_csrf_field_and_input(): void
    {
        $_SESSION = [];
        $_GET     = ['page' => '2', 'filters' => ['class' => ' 16 ']];
        $_POST    = ['name' => '  MariaLima  '];

        $field = csrf_field();
        $this->assertSame(csrf(), $field);
        $this->assertStringStartsWith('<input type="hidden" name="_token" value="', $field);

        $this->assertSame('MariaLima', input('name'));
        $this->assertSame('16', input('filters.class'));
        $this->assertSame('padrão', input('inexistente', 'padrão'));
        $this->assertSame(['page' => '2', 'filters' => ['class' => ' 16 '], 'name' => '  MariaLima  '], input());
    }

    public function test_cookie(): void
    {
        $backup  = $_COOKIE;
        $_COOKIE = ['tema' => 'escuro'];

        try {
            $this->assertSame('escuro', cookie('tema'));
            $this->assertSame('claro', cookie('inexistente', 'claro'));
            $this->assertNull(cookie('inexistente'));
            $this->assertSame(['tema' => 'escuro'], cookie());
        } finally {
            $_COOKIE = $backup;
        }
    }
}
