<?php

namespace MUCRM\engine\http\middleware;

use MUCRM\engine\http\idempotency as store;
use MUCRM\engine\http\status;
use MUCRM\engine\support\auth\auth;
use MUCRM\engine\support\request;

/**
 * Middleware 'idempotency': a request sent twice with the same Idempotency-Key header runs only
 * once (for example, a payment sent again because the connection dropped). Works on POST, PUT,
 * PATCH and DELETE. The kernel already applies it; without the header, nothing changes.
 *
 * It runs after the route's own middleware, and the key belongs to whoever sent it (API
 * token or signed-in user): nobody receives the stored response of someone else.
 *
 *   // on the route, if you removed the global one:
 *   uri::group(['middleware' => ['idempotency']], function () { ... });
 */
class idempotency extends middleware
{
    protected string $alias = 'idempotency';

    /** @var list<string> */
    private const WRITE_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    /** Applies the rule to writes that carry the header; other requests go straight through. */
    public function handle(): bool
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

        if (!in_array($method, self::WRITE_METHODS, true)) {
            return true;
        }

        $key = self::incoming_key();

        // webhook.signature already registered the key of this request.
        if ($key === null || $key === '' || store::in_progress()) {
            return true;
        }

        return self::guard('client:' . self::identity() . ':' . $key);
    }

    /** Who sent the request: the Authorization header or the users signed in on the session. */
    private static function identity(): string
    {
        $users = [];

        foreach (auth::guards() as $guard) {
            $users[$guard] = (string) $_SESSION[$guard . '_id'];
        }

        return hash('sha256', (string) request::current()->header('Authorization', '') . "\n" . json_encode($users));
    }

    /**
     * Runs the request once per key: the first one goes through (and the response is stored),
     * a repeat gets the same response without running again, one still in progress
     * gets 409, and the same key with a different body gets 422. Also used by
     * webhook.signature, with the event id.
     *
     * @param string $label              Key name in the messages (Idempotency-Key, X-Webhook-Id).
     * @param bool   $retryOnServerError A 5xx response is not stored: the next attempt runs again.
     */
    public static function guard(string $key, string $label = store::HEADER, bool $retryOnServerError = false): bool
    {
        $method      = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $path        = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
        $body        = request::raw_body();

        // A form with files: PHP leaves the raw body empty, so the fields and files stand in for it.
        if ($body === '' && ($_POST !== [] || $_FILES !== [])) {
            $body = self::form_body();
        }

        $fingerprint = store::fingerprint($method, $path, $body);

        $existing = store::get($key);

        if (is_array($existing)) {
            if (($existing['fingerprint'] ?? null) !== $fingerprint) {
                if (!\MUCRM\engine\http\headers::sent()) {
                    status::send(422);
                    \MUCRM\engine\http\headers::set('Content-Type: application/json; charset=UTF-8');
                }

                echo json_encode([
                    'message' => "{$label} já usada com outro pedido.",
                ], JSON_UNESCAPED_UNICODE);

                return false;
            }

            if (($existing['status'] ?? '') === 'pending') {
                if (!\MUCRM\engine\http\headers::sent()) {
                    status::send(409);
                    \MUCRM\engine\http\headers::set('Content-Type: application/json; charset=UTF-8');
                }

                echo json_encode([
                    'message' => "Pedido com esta {$label} ainda em andamento.",
                ], JSON_UNESCAPED_UNICODE);

                return false;
            }

            if (($existing['status'] ?? '') === 'completed') {
                store::replay($existing);
            }
        }

        if (!store::begin($key, $fingerprint, 86400, $retryOnServerError)) {
            // Another request with the same key started at this same moment.
            $again = store::get($key);

            if (is_array($again) && ($again['status'] ?? '') === 'completed') {
                store::replay($again);
            }

            if (!\MUCRM\engine\http\headers::sent()) {
                status::send(409);
                \MUCRM\engine\http\headers::set('Content-Type: application/json; charset=UTF-8');
            }

            echo json_encode([
                'message' => "Pedido com esta {$label} ainda em andamento.",
            ], JSON_UNESCAPED_UNICODE);

            return false;
        }

        return true;
    }

    /** Fields and file contents of a form with uploads, as text. */
    private static function form_body(): string
    {
        $files = [];

        array_walk_recursive($_FILES, static function (mixed $value) use (&$files): void {
            $files[] = is_string($value) && is_uploaded_file($value) ? hash_file('sha256', $value) : $value;
        });

        // The temporary file name changes on every request, so it does not go in: its content hash went above.
        return serialize([$_POST, $files]);
    }

    private static function incoming_key(): ?string
    {
        $headers = function_exists('getallheaders') ? (getallheaders() ?: []) : [];

        foreach ($headers as $name => $value) {
            if (strcasecmp((string) $name, store::HEADER) === 0) {
                return trim((string) $value);
            }
        }

        $server = $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? null;

        return is_string($server) ? trim($server) : null;
    }
}
