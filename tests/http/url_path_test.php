<?php

namespace MUCRM\Tests\http;

use MUCRM\engine\support\url_manager;
use PHPUnit\Framework\TestCase;

/**
 * A rota vem da URL (REQUEST_URI), como no Laravel: sem ?route= e sem regra própria
 * no servidor web. A pasta do site vem do SCRIPT_NAME do public/index.php.
 */
class url_path_test extends TestCase
{
    /** @return array{SCRIPT_NAME: string, REQUEST_URI: string} */
    private static function server(string $script, string $uri): array
    {
        return ['SCRIPT_NAME' => $script, 'REQUEST_URI' => $uri];
    }

    public function test_domain_pointing_to_public(): void
    {
        $server = self::server('/index.php', '/admin/entrar?x=1');

        $this->assertSame('', url_manager::base_path($server));
        $this->assertSame('/admin/entrar', url_manager::request_path($server));
        $this->assertSame('/', url_manager::request_path(self::server('/index.php', '/')));
        $this->assertSame('/', url_manager::request_path(self::server('/index.php', '/?page=2')));
    }

    public function test_trailing_slash_and_encoded_characters(): void
    {
        $this->assertSame('/produtos', url_manager::request_path(self::server('/index.php', '/produtos/')));
        $this->assertSame('/busca/café', url_manager::request_path(self::server('/index.php', '/busca/caf%C3%A9')));
    }

    public function test_root_htaccess_sending_everything_to_public(): void
    {
        // Hospedagem compartilhada: o domínio aponta para a raiz do projeto e o .htaccess
        // de lá manda tudo para public/. A URL não tem /public.
        $server = self::server('/public/index.php', '/produtos/galaxy');

        $this->assertSame('', url_manager::base_path($server));
        $this->assertSame('/produtos/galaxy', url_manager::request_path($server));
    }

    public function test_project_in_a_subfolder(): void
    {
        // XAMPP: htdocs/loja, acessado em localhost/loja (o .htaccess da raiz manda para public/).
        $server = self::server('/loja/public/index.php', '/loja/admin/entrar');

        $this->assertSame('/loja', url_manager::base_path($server));
        $this->assertSame('/admin/entrar', url_manager::request_path($server));
        $this->assertSame('/', url_manager::request_path(self::server('/loja/public/index.php', '/loja/')));

        // Subpasta apontando direto para public/ (localhost/loja/public/...).
        $direct = self::server('/loja/public/index.php', '/loja/public/admin');

        $this->assertSame('/loja/public', url_manager::base_path($direct));
        $this->assertSame('/admin', url_manager::request_path($direct));
    }

    public function test_folder_prefix_only_matches_whole_segments(): void
    {
        $server = self::server('/loja/index.php', '/lojas/promocao');

        $this->assertSame('/lojas/promocao', url_manager::request_path($server));
    }

    public function test_server_without_url_rewriting(): void
    {
        $this->assertSame('/produtos', url_manager::request_path(self::server('/index.php', '/index.php/produtos')));
        $this->assertSame('/', url_manager::request_path(self::server('/index.php', '/index.php')));
    }

    public function test_absolute_form_and_windows_separators(): void
    {
        $this->assertSame('/produtos', url_manager::request_path(self::server('/index.php', 'http://site.com.br/produtos?a=1')));
        $this->assertSame('/loja', url_manager::base_path(self::server('\\loja\\index.php', '/loja/x')));
    }

    public function test_query_string_route_is_just_a_parameter(): void
    {
        // ?route= não escolhe mais a rota: vale o caminho da URL.
        $this->assertSame('/', url_manager::request_path(self::server('/index.php', '/?route=/admin')));
    }
}
