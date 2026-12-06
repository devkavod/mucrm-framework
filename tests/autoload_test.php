<?php

namespace MUCRM\Tests;

use Composer\InstalledVersions;
use PHPUnit\Framework\TestCase;

/**
 * engine/autoload.php (carregado pelo "files" do composer.json): constantes de caminho
 * apontando para a raiz do projeto que instalou o pacote.
 */
class autoload_test extends TestCase
{
    public function test_root_is_the_composer_root_package(): void
    {
        $root = realpath(InstalledVersions::getRootPackage()['install_path']);

        $this->assertSame($root, MUCRM_ROOT);
        $this->assertSame($root . DIRECTORY_SEPARATOR . 'app', MUCRM_APP_PATH);
    }

    public function test_base_path_is_root_with_forward_slashes(): void
    {
        $this->assertSame(str_replace('\\', '/', MUCRM_ROOT), MUCRM_BASE_PATH);
    }
}
