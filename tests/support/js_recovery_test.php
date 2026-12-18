<?php

namespace MUCRM\Tests\support;

use MUCRM\engine\support\{translator, vite};
use MUCRM\Tests\inertia\inertia_case;

require_once __DIR__ . '/../inertia/inertia_case.php';

/** js_recovery(): arquivo do build que não carrega não pode deixar a tela branca. */
class js_recovery_test extends inertia_case
{
    private string $locale = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->locale = translator::get_locale();
    }

    protected function tearDown(): void
    {
        translator::set_locale($this->locale);
        parent::tearDown();
    }

    /** @return array<string, string> */
    private function texts(string $html): array
    {
        $this->assertSame(1, preg_match('/^<script>window\.__MUCRM_RECOVERY__=(\{.*?\}\});/', $html, $match), $html);

        return json_decode($match[1], true, flags: JSON_THROW_ON_ERROR)['text'];
    }

    public function test_texts_follow_the_page_language(): void
    {
        translator::set_locale('pt_BR');
        $this->assertSame([
            'failed'  => 'Não foi possível abrir esta página.',
            'retry'   => 'Tentar de novo',
            'stale'   => 'A página ficou aberta por muito tempo. Confira os dados e tente de novo.',
            'expired' => 'Sua sessão venceu. Entre de novo para continuar.',
        ], $this->texts(js_recovery()));

        translator::set_locale('en');
        $this->assertSame('Try again', $this->texts(js_recovery())['retry']);
    }

    public function test_one_script_that_retries_the_build_files(): void
    {
        $html = js_recovery();

        $this->assertStringContainsString('recovery.retry = function', $html);
        $this->assertStringContainsString("indexOf('/build/')", $html);
        $this->assertSame(1, substr_count($html, '<script>'));
        $this->assertSame(1, substr_count($html, '</script>'));
    }

    public function test_dev_server_does_not_reload(): void
    {
        $this->project_file('public/hot', 'http://vite.test:5173');
        vite::flush();

        $html = js_recovery();

        $this->assertStringNotContainsString('retry = function', $html, 'O erro do Vite sumiria da tela.');
        $this->assertCount(4, $this->texts($html));
    }
}
