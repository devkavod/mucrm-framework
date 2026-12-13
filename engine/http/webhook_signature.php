<?php

namespace MUCRM\engine\http;

/**
 * Assinatura de webhook: quem envia assina, quem recebe confere.
 *
 * Cabeçalhos:
 *
 *   X-Webhook-Id: 0f8e...          id do evento, o mesmo em todas as tentativas
 *   X-Timestamp:  1765630800       hora do envio (segundos Unix)
 *   X-Signature:  sha256=9c1d...   HMAC-SHA256 de "{X-Timestamp}.{corpo}" com o segredo
 *
 * A hora entra na conta: quem copiar uma requisição antiga não consegue trocar o
 * X-Timestamp sem invalidar a assinatura, e o recebedor recusa o que tiver mais de 5
 * minutos. Na troca de segredo, o X-Signature pode trazer mais de uma assinatura
 * separada por vírgula; basta uma bater.
 *
 * Conferir no destino (qualquer linguagem; em PHP):
 *
 *   $esperado = 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $corpoCru, $segredo);
 *   hash_equals($esperado, $assinatura) && abs(time() - (int) $timestamp) <= 300;
 */
final class webhook_signature
{
    public const HEADER_ID        = 'X-Webhook-Id';
    public const HEADER_TIMESTAMP = 'X-Timestamp';
    public const HEADER_SIGNATURE = 'X-Signature';

    /** Janela padrão (segundos) para aceitar o X-Timestamp, para frente ou para trás. */
    public const TOLERANCE = 300;

    /** Motivos de recusa devolvidos por check(). */
    public const MISSING   = 'missing';
    public const EXPIRED   = 'expired';
    public const INVALID   = 'invalid';

    /** Assinatura de um corpo: "sha256={hex}". */
    public static function sign(string $body, string $secret, int $timestamp): string
    {
        if ($secret === '') {
            throw new \InvalidArgumentException('Segredo do webhook vazio.');
        }

        return 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
    }

    /**
     * Cabeçalhos para enviar o corpo assinado.
     *
     * @return array{X-Timestamp: string, X-Signature: string}
     */
    public static function headers(string $body, string $secret, ?int $timestamp = null): array
    {
        $timestamp ??= time();

        return [
            self::HEADER_TIMESTAMP => (string) $timestamp,
            self::HEADER_SIGNATURE => self::sign($body, $secret, $timestamp),
        ];
    }

    /**
     * Confere a assinatura e a janela de tempo. Devolve null quando vale, ou o motivo:
     * missing (faltam cabeçalhos), expired (fora da janela) ou invalid.
     *
     * @param string|list<string> $secrets Um segredo, ou o atual e os anteriores (troca de segredo).
     */
    public static function check(
        string $body,
        ?string $signature,
        ?string $timestamp,
        string|array $secrets,
        int $tolerance = self::TOLERANCE,
        ?int $now = null
    ): ?string {
        $signature = trim((string) $signature);
        $timestamp = trim((string) $timestamp);

        if ($signature === '' || $timestamp === '') {
            return self::MISSING;
        }

        if (!ctype_digit($timestamp)) {
            return self::INVALID;
        }

        $now ??= time();

        if (abs($now - (int) $timestamp) > max(0, $tolerance)) {
            return self::EXPIRED;
        }

        $secrets = array_values(array_filter((array) $secrets, static fn ($s): bool => is_string($s) && $s !== ''));

        if ($secrets === []) {
            throw new \InvalidArgumentException('Nenhum segredo configurado para conferir o webhook.');
        }

        // Várias assinaturas separadas por vírgula (o remetente trocando de segredo).
        $given = array_filter(array_map('trim', explode(',', strtolower($signature))));

        foreach ($secrets as $secret) {
            $expected = self::sign($body, $secret, (int) $timestamp);

            foreach ($given as $candidate) {
                if (hash_equals($expected, $candidate)) {
                    return null;
                }
            }
        }

        return self::INVALID;
    }

    /** Id novo para um evento (32 hex). */
    public static function new_id(): string
    {
        return bin2hex(random_bytes(16));
    }
}
