<?php

namespace MUCRM\Tests\console;

use MUCRM\Tests\support\temp_project;
use PHPUnit\Framework\TestCase;

/** Sessão num comando que já escreveu na tela: funciona só na memória, sem aviso do PHP. */
class terminal_session_test extends TestCase
{
    public function test_session_after_output_gives_no_warning(): void
    {
        $root = temp_project::create('mucrm_term_', ['sessao.php' => <<<'PHP'
<?php
error_reporting(E_ALL);
ini_set('display_errors', '1');
require __DIR__ . '/vendor/autoload.php';

echo "Importando...\n";
flush();

use MUCRM\engine\support\session;

session::start();
session::set('user_id', 7);
session::start();
echo 'usuario=' . session::get('user_id') . ' token=' . strlen((string) session::get('_token')) . "\n";
PHP]);

        try {
            $process = proc_open([PHP_BINARY, $root . '/sessao.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, getenv());
            $out     = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            proc_close($process);

            $this->assertSame("Importando...\nusuario=7 token=64\n", str_replace("\r\n", "\n", $out));
        } finally {
            temp_project::remove($root);
        }
    }
}
