<?php

namespace MUCRM\engine\auth;

/**
 * TOTP (RFC 6238): the 6-digit code of authenticator apps, which changes every 30 seconds.
 * It needs no external package.
 */
final class totp
{
    private const BASE32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    /** New random secret for a user, in the text format authenticator apps accept (base32). */
    public static function secret(int $bytes = 20): string
    {
        return self::base32_encode(random_bytes(max(10, $bytes)));
    }

    /** The code valid at this moment ($period: seconds each code lasts; $digits: its length). */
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

    /**
     * Is the code right? $window accepts that many codes before and after the current one, because
     * the phone's clock can be a little off.
     */
    public static function verify(string $secret, string $code, int $window = 1, ?int $timestamp = null, int $period = 30): bool
    {
        return self::matching_step($secret, $code, $window, $timestamp, $period) !== null;
    }

    /**
     * Number of the time interval (timestamp / period) the code belongs to, or null when the code is
     * wrong. Save this number when the code is accepted, so the same code does not work twice.
     */
    public static function matching_step(string $secret, string $code, int $window = 1, ?int $timestamp = null, int $period = 30): ?int
    {
        $code = trim($code);
        $timestamp ??= time();

        for ($i = -$window; $i <= $window; $i++) {
            $moment = $timestamp + ($i * $period);

            if (hash_equals(self::code($secret, $moment, $period), $code)) {
                return intdiv($moment, max(1, $period));
            }
        }

        return null;
    }

    /**
     * Address (otpauth://...) to put in the QR code that the authenticator app reads.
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
