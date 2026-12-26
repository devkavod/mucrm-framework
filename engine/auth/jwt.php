<?php

namespace MUCRM\engine\auth;

use RuntimeException;

/**
 * Creates and reads JWTs with no external package. A JWT is a signed text in three parts:
 * header.payload.signature (payload = the data it carries).
 *
 * HS256: the same secret signs and checks. RS256: a private key signs and the public key
 * (PEM text) checks.
 */
final class jwt
{
    /**
     * Creates a signed token with the data in $payload.
     *
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $headers
     */
    public static function encode(array $payload, string $key, string $alg = 'HS256', array $headers = []): string
    {
        $header = array_merge(['typ' => 'JWT', 'alg' => $alg], $headers);
        $segments = [
            self::b64(json_encode($header, JSON_UNESCAPED_SLASHES)),
            self::b64(json_encode($payload, JSON_UNESCAPED_SLASHES)),
        ];
        $signing = implode('.', $segments);
        $segments[] = self::b64(self::sign($signing, $key, $alg));

        return implode('.', $segments);
    }

    /**
     * Checks the signature and the dates of the token and returns its data.
     *
     * @return array<string, mixed>
     */
    public static function decode(string $token, string $key, string $alg = 'HS256'): array
    {
        $parts = explode('.', $token);

        if (count($parts) !== 3) {
            throw new RuntimeException('JWT inválido.');
        }

        [$h64, $p64, $s64] = $parts;
        $header = json_decode(self::ub64($h64), true);

        if (!is_array($header) || ($header['alg'] ?? '') !== $alg) {
            throw new RuntimeException('Algoritmo JWT inesperado.');
        }

        $signing = $h64 . '.' . $p64;
        $signature = self::ub64($s64);

        if (!self::verify($signing, $signature, $key, $alg)) {
            throw new RuntimeException('Assinatura JWT inválida.');
        }

        $payload = json_decode(self::ub64($p64), true);

        if (!is_array($payload)) {
            throw new RuntimeException('Payload JWT inválido.');
        }

        $now = time();

        if (isset($payload['exp']) && (int) $payload['exp'] < $now) {
            throw new RuntimeException('JWT expirado.');
        }

        if (isset($payload['nbf']) && (int) $payload['nbf'] > $now) {
            throw new RuntimeException('JWT ainda não válido (nbf).');
        }

        return $payload;
    }

    private static function sign(string $data, string $key, string $alg): string
    {
        return match ($alg) {
            'HS256' => hash_hmac('sha256', $data, $key, true),
            'RS256' => self::openssl_sign($data, $key),
            default => throw new RuntimeException("Algoritmo JWT não suportado: {$alg}"),
        };
    }

    private static function verify(string $data, string $signature, string $key, string $alg): bool
    {
        // The public key (PEM) is known to everyone: if it worked as the HS256 secret, anyone could sign.
        if ($alg === 'HS256' && str_starts_with(ltrim($key), '-----BEGIN')) {
            return false;
        }

        return match ($alg) {
            'HS256' => hash_equals(hash_hmac('sha256', $data, $key, true), $signature),
            'RS256' => openssl_verify($data, $signature, $key, OPENSSL_ALGO_SHA256) === 1,
            default => false,
        };
    }

    private static function openssl_sign(string $data, string $privatePem): string
    {
        $ok = openssl_sign($data, $signature, $privatePem, OPENSSL_ALGO_SHA256);

        if (!$ok) {
            throw new RuntimeException('Falha ao assinar JWT RS256.');
        }

        return $signature;
    }

    private static function b64(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private static function ub64(string $data): string
    {
        $remainder = strlen($data) % 4;

        if ($remainder > 0) {
            $data .= str_repeat('=', 4 - $remainder);
        }

        $decoded = base64_decode(strtr($data, '-_', '+/'), true);

        if ($decoded === false) {
            throw new RuntimeException('Base64url inválido no JWT.');
        }

        return $decoded;
    }
}
