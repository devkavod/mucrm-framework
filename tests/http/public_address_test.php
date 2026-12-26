<?php

namespace MUCRM\Tests\http;

use MUCRM\engine\http\http;
use MUCRM\engine\http\public_address;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * URL digitada pelo cliente não pode alcançar o servidor nem a rede interna.
 */
class public_address_test extends TestCase
{
    /** @return array<string, array{0: string}> */
    public static function internal_urls(): array
    {
        $urls = [
            'http://127.0.0.1/', 'http://127.0.0.1:6379/', 'http://10.0.0.5/', 'http://172.16.0.1/', 'http://192.168.0.10/',
            'http://169.254.169.254/latest/meta-data/', 'http://100.100.100.200/', 'http://0.0.0.0/', 'http://224.0.0.1/',
            'http://[::1]/', 'http://[::]/', 'http://[::ffff:127.0.0.1]/', 'http://[fc00::1]/', 'http://[fe80::1]/', 'http://[64:ff9b::7f00:1]/', 'http://[2002:7f00:1::]/',
            'http://2130706433/', 'http://0x7f.1/', 'http://127.1/', 'http://0177.0.0.1/',
            'http://user:pass@exemplo.com/', 'http://exemplo.com\\@127.0.0.1/', "http://exemplo.com/\r\nHost: x", 'file:///etc/passwd', 'gopher://127.0.0.1/', '//127.0.0.1/', '',
        ];

        return array_combine(array_map('json_encode', $urls), array_map(static fn (string $url): array => [$url], $urls));
    }

    #[DataProvider('internal_urls')]
    public function test_internal_or_ambiguous_url_is_refused(string $url): void
    {
        $this->expectException(\InvalidArgumentException::class);
        public_address::resolve($url, static fn (): array => ['8.8.8.8']);
    }

    public function test_name_that_resolves_to_an_internal_address_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        // Basta um endereço interno entre os devolvidos pelo DNS.
        public_address::resolve('https://cliente.com.br/', static fn (): array => ['8.8.8.8', '10.0.0.5']);
    }

    public function test_public_url_returns_the_addresses_to_connect(): void
    {
        $this->assertSame(
            ['host' => 'cliente.com.br', 'port' => 443, 'addresses' => ['8.8.8.8']],
            public_address::resolve('https://Cliente.com.br/aviso?x=1', static fn (): array => ['8.8.8.8'])
        );
        $this->assertSame(8080, public_address::resolve('http://8.8.4.4:8080/')['port']);
        $this->assertSame(['2606:4700:4700::1111'], public_address::resolve('https://[2606:4700:4700::1111]/')['addresses']);
    }

    public function test_public_only_stops_before_connecting(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $port   = (int) substr(strrchr((string) stream_socket_get_name($server, false), ':'), 1);

        foreach (["http://127.0.0.1:{$port}/", "http://localhost:{$port}/"] as $url) {
            try {
                http::timeout(2)->public_only()->retry(3, 0)->get($url);
                $this->fail('A chamada deveria ter sido recusada.');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('rede interna', $e->getMessage());
            }
        }

        $this->assertFalse(@stream_socket_accept($server, 0), 'nenhuma conexão chegou ao servidor interno');
    }
}
