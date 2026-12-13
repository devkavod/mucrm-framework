<?php

namespace MUCRM\Tests\http;

use MUCRM\engine\http\webhook_signature;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Assinatura de webhook: o que o remetente manda e o que o destino confere.
 */
class webhook_signature_test extends TestCase
{
    private const SECRET = 'segredo-do-erp-0123456789';
    private const BODY   = '{"evento":"fatura.paga","fatura":1042,"valor":"1520.30"}';
    private const NOW    = 1765630800;

    public function test_signature_is_hmac_of_timestamp_dot_body(): void
    {
        // O destino em qualquer linguagem refaz esta conta.
        $expected = 'sha256=' . hash_hmac('sha256', self::NOW . '.' . self::BODY, self::SECRET);

        $this->assertSame($expected, webhook_signature::sign(self::BODY, self::SECRET, self::NOW));
        $this->assertSame(
            ['X-Timestamp' => (string) self::NOW, 'X-Signature' => $expected],
            webhook_signature::headers(self::BODY, self::SECRET, self::NOW)
        );
    }

    public function test_known_vector(): void
    {
        // Valor fixo: se a fórmula mudar, os destinos que já conferem quebram.
        $this->assertSame(
            'sha256=' . hash_hmac('sha256', '1700000000.{}', 'abc'),
            webhook_signature::sign('{}', 'abc', 1700000000)
        );
        $this->assertSame(71, strlen(webhook_signature::sign('', 'abc', 1)));
    }

    public function test_headers_use_now_by_default(): void
    {
        $headers = webhook_signature::headers(self::BODY, self::SECRET);

        $this->assertEqualsWithDelta(time(), (int) $headers['X-Timestamp'], 2);
        $this->assertNull(webhook_signature::check(self::BODY, $headers['X-Signature'], $headers['X-Timestamp'], self::SECRET));
    }

    public function test_valid_signature_passes(): void
    {
        $signature = webhook_signature::sign(self::BODY, self::SECRET, self::NOW);

        $this->assertNull(webhook_signature::check(self::BODY, $signature, (string) self::NOW, self::SECRET, 300, self::NOW));
        // Hexadecimal maiúsculo e espaços também valem.
        $this->assertNull(webhook_signature::check(self::BODY, '  ' . strtoupper($signature) . ' ', ' ' . self::NOW . ' ', self::SECRET, 300, self::NOW));
    }

    /** @return array<string, array{?string, ?string, string}> */
    public static function refused(): array
    {
        $ok = webhook_signature::sign(self::BODY, self::SECRET, self::NOW);

        return [
            'sem assinatura'      => [null, (string) self::NOW, webhook_signature::MISSING],
            'assinatura vazia'    => ['', (string) self::NOW, webhook_signature::MISSING],
            'sem timestamp'       => [$ok, null, webhook_signature::MISSING],
            'timestamp texto'     => [$ok, 'ontem', webhook_signature::INVALID],
            'timestamp negativo'  => [$ok, '-' . self::NOW, webhook_signature::INVALID],
            'outro segredo'       => [webhook_signature::sign(self::BODY, 'outro', self::NOW), (string) self::NOW, webhook_signature::INVALID],
            'sem prefixo'         => [substr($ok, 7), (string) self::NOW, webhook_signature::INVALID],
            'outro algoritmo'     => ['sha1=' . hash_hmac('sha1', self::NOW . '.' . self::BODY, self::SECRET), (string) self::NOW, webhook_signature::INVALID],
            // Trocar o X-Timestamp de um pedido capturado invalida a assinatura.
            'timestamp trocado'   => [$ok, (string) (self::NOW + 1), webhook_signature::INVALID],
        ];
    }

    #[DataProvider('refused')]
    public function test_refused(?string $signature, ?string $timestamp, string $reason): void
    {
        $this->assertSame($reason, webhook_signature::check(self::BODY, $signature, $timestamp, self::SECRET, 300, self::NOW));
    }

    public function test_tampered_body_is_refused(): void
    {
        $signature = webhook_signature::sign(self::BODY, self::SECRET, self::NOW);
        $tampered  = str_replace('1520.30', '9999.99', self::BODY);

        $this->assertSame(webhook_signature::INVALID, webhook_signature::check($tampered, $signature, (string) self::NOW, self::SECRET, 300, self::NOW));
        $this->assertSame(webhook_signature::INVALID, webhook_signature::check(self::BODY . ' ', $signature, (string) self::NOW, self::SECRET, 300, self::NOW));
    }

    public function test_time_window(): void
    {
        $at = static fn (int $ts): array => [webhook_signature::sign(self::BODY, self::SECRET, $ts), (string) $ts];

        [$sig, $ts] = $at(self::NOW - 300);
        $this->assertNull(webhook_signature::check(self::BODY, $sig, $ts, self::SECRET, 300, self::NOW), 'no limite ainda vale');

        [$sig, $ts] = $at(self::NOW - 301);
        $this->assertSame(webhook_signature::EXPIRED, webhook_signature::check(self::BODY, $sig, $ts, self::SECRET, 300, self::NOW), 'reenvio de 5 min e 1 s');

        [$sig, $ts] = $at(self::NOW + 301);
        $this->assertSame(webhook_signature::EXPIRED, webhook_signature::check(self::BODY, $sig, $ts, self::SECRET, 300, self::NOW), 'relógio adiantado');

        // A janela é configurável.
        [$sig, $ts] = $at(self::NOW - 900);
        $this->assertNull(webhook_signature::check(self::BODY, $sig, $ts, self::SECRET, 1800, self::NOW));
        $this->assertSame(webhook_signature::EXPIRED, webhook_signature::check(self::BODY, $sig, $ts, self::SECRET, 60, self::NOW));
    }

    public function test_expired_is_checked_before_the_signature(): void
    {
        // Pedido antigo não revela se a assinatura era boa.
        $this->assertSame(webhook_signature::EXPIRED, webhook_signature::check(self::BODY, 'sha256=lixo', (string) (self::NOW - 3600), self::SECRET, 300, self::NOW));
    }

    public function test_secret_rotation(): void
    {
        $old = webhook_signature::sign(self::BODY, 'segredo-antigo', self::NOW);
        $new = webhook_signature::sign(self::BODY, 'segredo-novo', self::NOW);

        // O destino aceita o novo e o antigo durante a troca.
        $this->assertNull(webhook_signature::check(self::BODY, $old, (string) self::NOW, ['segredo-novo', 'segredo-antigo'], 300, self::NOW));
        $this->assertNull(webhook_signature::check(self::BODY, $new, (string) self::NOW, ['segredo-novo', 'segredo-antigo'], 300, self::NOW));
        $this->assertSame(webhook_signature::INVALID, webhook_signature::check(self::BODY, $old, (string) self::NOW, ['segredo-novo'], 300, self::NOW));

        // O remetente manda as duas; basta uma bater.
        $this->assertNull(webhook_signature::check(self::BODY, "{$new}, {$old}", (string) self::NOW, 'segredo-antigo', 300, self::NOW));
        $this->assertNull(webhook_signature::check(self::BODY, "{$new},{$old}", (string) self::NOW, ['', 'segredo-novo'], 300, self::NOW));
    }

    public function test_no_secret_is_a_configuration_error(): void
    {
        $signature = webhook_signature::sign(self::BODY, self::SECRET, self::NOW);

        foreach (['', [], ['', '']] as $secrets) {
            try {
                webhook_signature::check(self::BODY, $signature, (string) self::NOW, $secrets, 300, self::NOW);
                $this->fail('Sem segredo deveria lançar.');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->expectException(\InvalidArgumentException::class);
        webhook_signature::sign(self::BODY, '', self::NOW);
    }

    public function test_new_id_is_random_hex(): void
    {
        $a = webhook_signature::new_id();

        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $a);
        $this->assertNotSame($a, webhook_signature::new_id());
    }
}
