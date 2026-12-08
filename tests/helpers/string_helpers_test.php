<?php

namespace MUCRM\Tests\helpers;

use MUCRM\engine\support\str;
use MUCRM\engine\support\stringable;
use PHPUnit\Framework\TestCase;

class string_helpers_test extends TestCase
{
    public function test_str_returns_class_or_fluent_wrapper(): void
    {
        $this->assertInstanceOf(str::class, str());
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', str()->uuid());

        $value = str('  Espada Lendária  ');
        $this->assertInstanceOf(stringable::class, $value);
        $this->assertSame('espada-lendaria', $value->trim()->slug()->to_string());
        $this->assertSame('  Espada Lendária  ', (string) $value, 'O wrapper deve ser imutável.');
        $this->assertSame('ESPADA', str('espada')->upper()->to_string());
        $this->assertTrue(str('MagoX')->starts_with('Mago'));
        $this->assertSame(5, str('Ação!')->length());
        $this->assertSame('"abc"', json_encode(str('abc')));
    }

    public function test_slug(): void
    {
        $this->assertSame('espada-do-dragao-1', slug('Espada do Dragão +1'));
        $this->assertSame('espada_do_dragao', slug('Espada do Dragão', '_'));
        $this->assertSame('n-a', slug('!!!'));

        // Hífen e sublinhado separam palavras: um slug pronto passa sem mudar.
        $this->assertSame('galaxy-s24-256gb', slug('galaxy-s24-256gb'));
        $this->assertSame('galaxy-s24', slug('Galaxy - S24'));
        $this->assertSame('nome-do-item', slug('nome_do_item'));
        $this->assertSame('nome_do_item', slug('nome-do-item', '_'));
        $this->assertSame('a-b', slug('--a--b--'));
    }

    public function test_case_conversions(): void
    {
        $this->assertSame('nomeDoItem', camel('nome do item'));
        $this->assertSame('nomeDoItem', camel('nome_do_item'));
        $this->assertSame('NomeDoItem', studly('nome-do-item'));
        $this->assertSame('nome_do_item', snake('NomeDoItem'));
        $this->assertSame('nome_do_item', snake('nome do item'));
        $this->assertSame('html_parser', snake('HTMLParser'));
        $this->assertSame('nome-do-item', kebab('NomeDoItem'));
        $this->assertSame('ação_rápida', snake('Ação Rápida'));
        $this->assertSame('', snake('   '));
    }

    public function test_limit_words_excerpt(): void
    {
        $this->assertSame('Espad...', limit('Espada Lendária', 5));
        $this->assertSame('Ação', limit('Ação', 10));
        $this->assertSame('Açã>', limit('Ação Rápida', 3, '>'));
        $this->assertSame('', limit(null));

        $this->assertSame('Um dois...', words('Um dois três quatro', 2));
        $this->assertSame('Um dois', words('Um dois', 5));
        $this->assertSame('...', words('Um dois', 0));

        $html = '<p>O <strong>Castle Siege</strong> começa   no domingo às 21h &amp; dura uma hora.</p>';
        $this->assertSame('O Castle Siege começa no domingo às 21h & dura uma hora.', excerpt($html));
        $this->assertSame('O Castle Siege começa no...', excerpt($html, 26));
        $this->assertSame('', excerpt(null));
    }

    public function test_uuid_and_ulid(): void
    {
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', uuid());
        $this->assertNotSame(uuid(), uuid());

        $first = ulid();

        // Espera o relógio avançar de fato: no Windows o usleep() pode voltar antes
        // de o milissegundo mudar, e duas ULIDs no mesmo ms têm o mesmo prefixo.
        $ms = (int) floor(microtime(true) * 1000);
        while ((int) floor(microtime(true) * 1000) <= $ms + 1) {
            usleep(500);
        }

        $second = ulid();

        $this->assertMatchesRegularExpression('/^[0-9A-HJKMNP-TV-Z]{26}$/', $first);
        $this->assertLessThan(0, strcmp(substr($first, 0, 10), substr($second, 0, 10)), 'ULID deve ser ordenável pelo tempo.');
    }
}
