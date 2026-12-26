<?php

namespace MUCRM\engine\http;

/**
 * Signs webhooks (calls from one system to another) and checks the signature of the ones received.
 *
 * Headers:
 *
 *   X-Webhook-Id: 0f8e...          event id, the same on every attempt
 *   X-Timestamp:  1765630800       send time (Unix seconds)
 *   X-Signature:  sha256=9c1d...   HMAC-SHA256 of "{X-Timestamp}.{body}" with the secret
 *   X-Webhook-Id-Signature: sha256=...   HMAC-SHA256 of "id:{X-Webhook-Id}.{X-Timestamp}.{body}"
 *
 * The last one proves that the id came from the sender. It is optional for the receiver:
 * without it, two events with the same body in the same second count as one.
 *
 * The time is part of the signature: whoever copies an old request cannot change X-Timestamp
 * without breaking the signature, and the receiver refuses anything older than 5 minutes.
 * While the secret is being changed, X-Signature may have more than one signature, separated by
 * commas; one right signature is enough.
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
    public const HEADER_ID_SIGNATURE = 'X-Webhook-Id-Signature';

    /** How far X-Timestamp may be from now, in seconds, before or after. */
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
     * Headers for sending the signed body. With the event id, the id is signed too.
     *
     * @return array<string, string>
     */
    public static function headers(string $body, string $secret, ?int $timestamp = null, ?string $id = null): array
    {
        $timestamp ??= time();

        $headers = [
            self::HEADER_TIMESTAMP => (string) $timestamp,
            self::HEADER_SIGNATURE => self::sign($body, $secret, $timestamp),
        ];

        if ($id !== null && $id !== '') {
            $headers[self::HEADER_ID_SIGNATURE] = self::sign_id($id, $body, $secret, $timestamp);
        }

        return $headers;
    }

    /**
     * Signature of the event id. The signed text starts with "id:", and the one in sign() starts
     * with a number, so one signature can never be used as the other.
     */
    public static function sign_id(string $id, string $body, string $secret, int $timestamp): string
    {
        if ($secret === '') {
            throw new \InvalidArgumentException('Segredo do webhook vazio.');
        }

        return 'sha256=' . hash_hmac('sha256', 'id:' . $id . '.' . $timestamp . '.' . $body, $secret);
    }

    /**
     * Was this id signed by the sender? The time is checked by check().
     *
     * @param string|list<string> $secrets
     */
    public static function id_is_signed(string $id, string $body, ?string $signature, ?string $timestamp, string|array $secrets): bool
    {
        $timestamp = trim((string) $timestamp);
        $given     = strtolower(trim((string) $signature));

        if ($id === '' || $given === '' || !ctype_digit($timestamp)) {
            return false;
        }

        foreach ((array) $secrets as $secret) {
            if (is_string($secret) && $secret !== '' && hash_equals(self::sign_id($id, $body, $secret, (int) $timestamp), $given)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Checks the signature and the time window. Returns null when it is valid, or the reason:
     * missing (headers absent), expired (outside the window), or invalid.
     *
     * @param string|list<string> $secrets One secret, or the new and the old one while it is being changed.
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

        // More than one signature, separated by commas (the sender is changing the secret).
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
