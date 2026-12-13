<?php

namespace MUCRM\engine\http\middleware;

use MUCRM\engine\http\idempotency as store;
use MUCRM\engine\http\status;

/**
 * Idempotência HTTP via cabeçalho Idempotency-Key (escrita: POST/PUT/PATCH/DELETE).
 * Já entra no kernel. Sem a chave, passa direto.
 *
 *   // na rota, se tirar o global:
 *   uri::group(['middleware' => ['idempotency']], function () { ... });
 */
class idempotency extends middleware
{
    protected string $alias = 'idempotency';

    /** @var list<string> */
    private const WRITE_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    public function handle(): bool
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

        if (!in_array($method, self::WRITE_METHODS, true)) {
            return true;
        }

        $key = self::incoming_key();

        if ($key === null || $key === '') {
            return true;
        }

        return self::guard($key);
    }

    /**
     * Roda o pedido uma vez só por chave: a primeira passa (e a resposta fica gravada),
     * a repetida recebe a mesma resposta sem rodar de novo, a que ainda está rodando
     * recebe 409 e a mesma chave com outro corpo recebe 422. Também usado pelo
     * webhook.signature, com o id do evento.
     *
     * @param string $label              Nome da chave nas mensagens (Idempotency-Key, X-Webhook-Id).
     * @param bool   $retryOnServerError Resposta 5xx não fica gravada: a nova tentativa roda de novo.
     */
    public static function guard(string $key, string $label = store::HEADER, bool $retryOnServerError = false): bool
    {
        $method      = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $path        = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
        $body        = \MUCRM\engine\support\request::raw_body();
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
            // Corrida: outra requisição gravou pending neste instante.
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
