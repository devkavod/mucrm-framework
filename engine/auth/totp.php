<?php

namespace MUCRM\engine\auth;

/**
 * TOTP (RFC 6238) — segundo fator baseado em tempo, sem pacote externo.
 */
final class totp
{
    private const BASE32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public static function secret(int $bytes = 20): string
    {
        return self::base32_encode(random_bytes(max(10, $bytes)));
    }

    public static function code(string $secret, ?int $timestamp = null, int $period = 30, int $digits = 6): string
    {
        $timestamp ??= time();
        $counter   = intdiv($timestamp, max(1, $period));
        $key       = self::base32_decode($secret);
        $bin       = pack('N*', 0, $counter);
        $hash      = hash_hmac('sha1', $bin, $key, true);
        $offset    = ord($hash[19]) & 0x0f;
        $value     = (
            ((ord($hash[$offset]) & 0x7f) << 24)
            | ((ord($hash[$offset + 1]) & 0xff) << 16)
            | ((ord($hash[$offset + 2]) & 0xff) << 8)
            | (ord($hash[$offset + 3]) & 0xff)
        );

        $mod = 10 ** $digits;

        return str_pad((string) ($value % $mod), $digits, '0', STR_PAD_LEFT);
    }

    public static function verify(string $secret, string $code, int $window = 1, ?int $timestamp = null, int $period = 30): bool
    {
        $code = trim($code);
        $timestamp ??= time();

        for ($i = -$window; $i <= $window; $i++) {
            $candidate = self::code($secret, $timestamp + ($i * $period), $period);

            if (hash_equals($candidate, $code)) {
                return true;
            }
        }

        return false;
    }

    /**
     * URI otpauth para apps autenticadores.
     */
    public static function provisioning_uri(string $secret, string $account, string $issuer = 'MUCRM'): string
    {
        $label = rawurlencode($issuer . ':' . $account);

        return 'otpauth://totp/' . $label . '?' . http_build_query([
            'secret' => $secret,
            'issuer' => $issuer,
            'algorithm' => 'SHA1',
            'digits' => 6,
            'period' => 30,
        ]);
    }

    private static function base32_encode(string $data): string
    {
        $binary = '';

        foreach (str_split($data) as $char) {
            $binary .= str_pad(decbin(ord($char)), 8, '0', STR_PAD_LEFT);
        }

        $output = '';

        foreach (str_split($binary, 5) as $chunk) {
            if (strlen($chunk) < 5) {
                $chunk = str_pad($chunk, 5, '0', STR_PAD_RIGHT);
            }

            $output .= self::BASE32[bindec($chunk)];
        }

        return $output;
    }

    private static function base32_decode(string $secret): string
    {
        $secret = strtoupper(preg_replace('/[^A-Z2-7]/', '', $secret) ?? '');
        $binary = '';

        foreach (str_split($secret) as $char) {
            $pos = strpos(self::BASE32, $char);

            if ($pos === false) {
                continue;
            }

            $binary .= str_pad(decbin($pos), 5, '0', STR_PAD_LEFT);
        }

        $output = '';

        foreach (str_split($binary, 8) as $chunk) {
            if (strlen($chunk) === 8) {
                $output .= chr(bindec($chunk));
            }
        }

        return $output;
    }
}
