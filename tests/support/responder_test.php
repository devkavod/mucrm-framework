<?php

namespace MUCRM\Tests\support;

use MUCRM\engine\inertia\manager;
use MUCRM\engine\support\responder;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * Atalhos de flash do responder (success, error, warning, info).
 */
class responder_test extends TestCase
{
    protected function setUp(): void
    {
        $_SESSION = [];
    }

    public function test_info_grava_flash_do_tipo_info(): void
    {
        $out = (new responder())->info('Pedido na fila.');

        $this->assertInstanceOf(responder::class, $out);
        $this->assertSame(
            ['message' => 'Pedido na fila.', 'type' => 'info'],
            $_SESSION['__flash_message']
        );
    }

    public function test_success_error_e_warning_mantem_o_contrato(): void
    {
        (new responder())->success('Salvo.');
        $this->assertSame('success', $_SESSION['__flash_message']['type']);
        $this->assertSame('Salvo.', $_SESSION['__flash_message']['message']);

        (new responder())->error('Falhou.');
        $this->assertSame('error', $_SESSION['__flash_message']['type']);

        (new responder())->warning('Atenção.');
        $this->assertSame('warning', $_SESSION['__flash_message']['type']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_info_chega_em_page_flash(): void
    {
        $_SESSION = [];
        (new responder())->info('Manutenção às 22h.');

        $flash = (new manager())->pull_flash();

        $this->assertSame(['info' => 'Manutenção às 22h.'], $flash);
        $this->assertSame([], (new manager())->pull_flash());
    }

    public function test_helper_res_devolve_responder(): void
    {
        $this->assertInstanceOf(responder::class, res());
        res()->info('Ok.');
        $this->assertSame('info', $_SESSION['__flash_message']['type']);
    }
}
