<?php

namespace MUCRM\Tests\support;

use MUCRM\engine\support\request_context;
use MUCRM\engine\support\translator;
use MUCRM\engine\support\validator;
use PHPUnit\Framework\TestCase;

/**
 * Tradutor do motor: locale, fallback, plural e mensagens de validação.
 */
class translator_test extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        translator::flush();
        translator::set_locale('pt_BR');
        translator::set_fallback('pt_BR');
        $_SESSION = [];
        unset($_SESSION['__flash_errors']);
    }

    protected function tearDown(): void
    {
        translator::flush();
        request_context::end();
        parent::tearDown();
    }

    public function test_portuguese_validation_message(): void
    {
        $this->assertSame(
            'O campo E-mail é obrigatório e não pode ficar vazio.',
            __('validation.required', ['attribute' => 'E-mail'])
        );
    }

    public function test_english_validation_message(): void
    {
        translator::set_locale('en');

        $this->assertSame(
            'The E-mail field is required and cannot be empty.',
            __('validation.required', ['attribute' => 'E-mail'])
        );
    }

    public function test_fallback_when_key_missing_in_active_locale(): void
    {
        translator::set_locale('xx_XX');
        translator::set_fallback('pt_BR');

        $this->assertSame(
            'O campo Nome é obrigatório e não pode ficar vazio.',
            __('validation.required', ['attribute' => 'Nome'])
        );
        $this->assertSame('validation.missing.key', __('validation.missing.key'));
    }

    public function test_same_key_in_two_locales(): void
    {
        $pt = __('validation.email', ['attribute' => 'Contato'], 'pt_BR');
        $en = __('validation.email', ['attribute' => 'Contato'], 'en');

        $this->assertStringContainsString('não parece válido', $pt);
        $this->assertStringContainsString('does not look valid', $en);
        $this->assertNotSame($pt, $en);
    }

    public function test_trans_alias_and_choice_plural(): void
    {
        $this->assertSame(__('errors.404.title'), trans('errors.404.title'));

        $this->assertSame('Nenhum item', trans_choice('validation.items', 0));
        $this->assertSame('Um item', trans_choice('validation.items', 1));
        $this->assertSame('3 itens', trans_choice('validation.items', 3));

        translator::set_locale('en');
        $this->assertSame('3 items', trans_choice('validation.items', 3));
    }

    public function test_error_pages_keys_exist(): void
    {
        foreach (['403', '404', '405', '419', '500', '503', '4xx', '5xx'] as $code) {
            $this->assertTrue(translator::has("errors.{$code}.title"));
            $this->assertTrue(translator::has("errors.{$code}.message"));
        }
    }

    public function test_validator_uses_translator_locale(): void
    {
        $_SESSION = [];
        translator::set_locale('en');

        $ok = validator::make(['email' => ''], 'email', 'required');

        $this->assertFalse($ok);
        $this->assertSame(
            'The Email field is required and cannot be empty.',
            $_SESSION['__flash_errors']['email']
        );
    }

    public function test_locale_stored_in_request_context(): void
    {
        request_context::start('test-locale');
        translator::set_locale('en');

        $this->assertSame('en', request_context::get('locale'));
        $this->assertSame('en', translator::get_locale());
    }
}
