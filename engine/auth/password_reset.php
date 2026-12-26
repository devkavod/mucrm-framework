<?php

namespace MUCRM\engine\auth;

use MUCRM\engine\eloquent\builder;
use MUCRM\engine\eloquent\container;
use MUCRM\engine\support\auth\auth;
use MUCRM\engine\support\hash;
use MUCRM\engine\support\url_manager;

/**
 * Password recovery: a token that works once and for a short time. The database keeps only its hash.
 *
 *   // POST /forgot-password: the same answer whether the account exists or not.
 *   password_reset::send_link($email, function (object $user, string $token): void {
 *       mailer::queue($user->email, new password_reset_mail($user, $token));
 *   });
 *
 *   // POST /reset-password
 *   $result = password_reset::reset($email, $token, $newPassword);   // true, 'invalid', or 'expired'
 *
 * Table password_reset_tokens (email, token, created_at); make:auth creates the migration.
 * One token per email: asking again replaces the previous one. Changing the password drops the user's
 * other sessions (see auth::user()).
 *
 * config/auth.php:
 *   'passwords' => [
 *       'table'    => 'password_reset_tokens',
 *       'expire'   => 60,   // minutes the link stays valid
 *       'throttle' => 60,   // seconds between two emails for the same account
 *   ],
 */
final class password_reset
{
    /** Table that stores the tokens. */
    public static function table(): string
    {
        return (string) (config('auth.passwords.table') ?: 'password_reset_tokens');
    }

    /** Minutes the link works. */
    public static function expire_minutes(): int
    {
        return max(1, (int) (config('auth.passwords.expire') ?: 60));
    }

    /** Seconds before another email can be sent to the same account. */
    public static function throttle_seconds(): int
    {
        $configured = config('auth.passwords.throttle');

        return $configured === null ? 60 : max(0, (int) $configured);
    }

    /**
     * Builds the link for the email's account and calls $send($user, $token). Returns 'sent',
     * 'throttled' (asked again before the interval) or 'unknown' (email with no account).
     * Show the same message in all three cases: saying "does not exist" reveals who is a customer.
     *
     * @param callable(object, string): void $send
     */
    public static function send_link(string $email, callable $send, ?int $now = null): string
    {
        // Before looking for the user: this error must not reveal whether the account exists.
        url_manager::require_fixed_url('O link de redefinição de senha');

        $now   = $now ?? time();
        $email = self::normalize($email);
        $user  = $email === '' ? null : self::find_user($email);

        if ($user === null) {
            return 'unknown';
        }

        $row = self::row($email);

        if ($row !== null && $now - self::created_at($row) < self::throttle_seconds()) {
            return 'throttled';
        }


        $send($user, self::create_token($user, $now));

        return 'sent';
    }

    /**
     * A new token for the user (replaces the previous one). Only the hash goes to the database.
     */
    public static function create_token(object $user, ?int $now = null): string
    {
        $email = self::normalize((string) ($user->email ?? ''));

        if ($email === '') {
            throw new \InvalidArgumentException('Usuário sem e-mail: não dá para gerar o link de senha.');
        }

        $token = bin2hex(random_bytes(32));

        self::delete_rows('email = ?', [$email]);
        self::query()->insert([
            'email'      => $email,
            'token'      => self::hash_token($token),
            'created_at' => date('Y-m-d H:i:s', $now ?? time()),
        ]);

        return $token;
    }

    /**
     * Is the token valid for the email? Returns true, 'invalid', or 'expired'; never false. The type
     * is bool|string because PHP 8.1 does not accept true|string.
     */
    public static function check(string $email, string $token, ?int $now = null): bool|string
    {
        $row = self::row(self::normalize($email));

        if ($row === null || $token === '' || !hash_equals((string) $row->token, self::hash_token($token))) {
            return 'invalid';
        }

        if (($now ?? time()) - self::created_at($row) > self::expire_minutes() * 60) {
            return 'expired';
        }

        return true;
    }

    /**
     * Changes the password and deletes the token (single use). true, 'invalid', or 'expired'.
     * The user's other sessions drop on the next request, and their API tokens are deleted.
     */
    public static function reset(string $email, string $token, string $password, ?int $now = null): bool|string
    {
        $email  = self::normalize($email);
        $result = self::check($email, $token, $now);

        if ($result !== true) {
            // The link expired: delete the token.
            if ($result === 'expired') {
                self::delete($email);
            }

            return $result;
        }

        $user = self::find_user($email);

        if ($user === null) {
            self::delete($email);

            return 'invalid';
        }

        // Delete before saving the password: two tabs with the same link must not both change it.
        if (self::delete_rows('email = ? AND token = ?', [$email, self::hash_token($token)]) < 1) {
            return 'invalid';
        }

        auth::force_fill($user, ['password' => hash::make($password)]);
        $user->save();
        auth::revoke_tokens($user);

        return true;
    }

    /** Deletes the token for the email. */
    public static function delete(string $email): void
    {
        self::delete_rows('email = ?', [self::normalize($email)]);
    }

    /**
     * Deletes expired tokens. Returns how many. To run it every day, call it from an app
     * command with schedule() '@daily' (php mucrm make:command).
     */
    public static function prune(?int $now = null): int
    {
        $limit = date('Y-m-d H:i:s', ($now ?? time()) - self::expire_minutes() * 60);

        return self::delete_rows('created_at < ?', [$limit]);
    }

    private static function query(): builder
    {
        return new builder(container::get('db'), self::table());
    }

    /**
     * DELETE with the count of deleted rows (the builder only returns true/false, and
     * single use needs to know whether this request was the one that deleted the token).
     *
     * @param list<string> $bindings
     */
    private static function delete_rows(string $where, array $bindings): int
    {
        $table = self::table();

        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $table)) {
            throw new \InvalidArgumentException("Nome de tabela inválido: [{$table}].");
        }

        $statement = container::get('db')->prepare("DELETE FROM {$table} WHERE {$where}");
        $statement->execute($bindings);

        return (int) $statement->rowCount();
    }

    private static function row(string $email): ?object
    {
        if ($email === '') {
            return null;
        }

        $row = self::query()->where('email', $email)->first();

        return is_object($row) ? $row : null;
    }

    private static function find_user(string $email): ?object
    {
        $user = auth::model()::query()->where('email', $email)->first();

        return is_object($user) ? $user : null;
    }

    private static function created_at(object $row): int
    {
        $value = $row->created_at ?? null;

        if ($value instanceof \DateTimeInterface) {
            return $value->getTimestamp();
        }

        $time = strtotime((string) $value);

        return $time === false ? 0 : $time;
    }

    private static function hash_token(string $token): string
    {
        return hash('sha256', $token);
    }

    private static function normalize(string $email): string
    {
        return mb_strtolower(trim($email));
    }
}
