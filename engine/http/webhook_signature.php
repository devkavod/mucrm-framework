<?php

namespace MUCRM\engine\http;

/**
 * Webhook signature: the sender signs, the receiver checks.
 *
 * Headers:
 *
 *   X-Webhook-Id: 0f8e...          event id, the same on every attempt
 *   X-Timestamp:  1765630800       send time (Unix seconds)
 *   X-Signature:  sha256=9c1d...   HMAC-SHA256 of "{X-Timestamp}.{body}" with the secret
 *
 * The time is part of the signature: copying an old request cannot change
 * X-Timestamp without invalidating it, and the receiver rejects anything older
 * than 5 minutes. While rotating secrets, X-Signature may carry more than one
 * signature separated by commas; one match is enough.
 *
 * Check on the receiving side (any language; in PHP):
 *
 *   $expected = 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret);
 *   hash_equals($expected, $signature) && abs(time() - (int) $timestamp) <= 300;
 */
final class webhook_signature
{
    public const HEADER_ID        = 'X-Webhook-Id';
    public const HEADER_TIMESTAMP = 'X-Timestamp';
    public const HEADER_SIGNATURE = 'X-Signature';

    /** Default window (seconds) for accepting X-Timestamp, ahead or behind. */
    public const TOLERANCE = 300;

    /** Rejection reasons returned by check(). */
    public const MISSING   = 'missing';
    public const EXPIRED   = 'expired';
    public const INVALID   = 'invalid';

    /** Signature of a body: "sha256={hex}". */
    public static function sign(string $body, string $secret, int $timestamp): string
    {
        if ($secret === '') {
            throw new \InvalidArgumentException('Segredo do webhook vazio.');
        }

        return 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
    }

    /**
     * Headers for sending the signed body.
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
     * Checks the signature and the time window. Returns null when it is valid, or the reason:
     * missing (headers absent), expired (outside the window), or invalid.
     *
     * @param string|list<string> $secrets One secret, or the current one plus the previous (secret rotation).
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

        // Several signatures separated by commas (the sender rotating secrets).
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

    /** New id for an event (32 hex). */
    public static function new_id(): string
    {
        return bin2hex(random_bytes(16));
    }
}
