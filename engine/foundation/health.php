<?php

namespace MUCRM\engine\foundation;

use MUCRM\engine\core\kernel;
use MUCRM\engine\database\connection;
use MUCRM\engine\http\status;
use MUCRM\engine\support\url_manager;

/**
 * Rota de saúde: GET /up, para o painel de deploy e o monitor de uptime.
 *
 *   200 {"status":"ok","database":"ok"}       o site sobe e o banco responde
 *   503 {"status":"down","database":"falhou"} o banco não responde (o erro vai para o log)
 *
 * Sem banco configurado (DB_CONNECTION vazio), confere só que o site sobe. Em modo
 * manutenção a resposta é o 503 da manutenção. Se o projeto tiver uma rota GET /up
 * própria, a do projeto vale e esta não responde.
 *
 * Não deixa arquivo de sessão: o monitor chama a cada minuto, sem cookie.
 */
final class health
{
    public const PATH = '/up';

    /**
     * Chamado pelo kernel antes do roteador. Responde /up e devolve true; devolve false
     * quando a requisição é outra (ou o projeto tem a própria rota /up).
     */
    public static function intercept(object $router): bool
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $routes = method_exists($router, 'get_routes') ? $router->get_routes() : [];

        if (!self::handles($method, url_manager::request_path(), $routes)) {
            return false;
        }

        [$code, $body] = self::response();

        self::forget_new_session();
        kernel::flush_output_buffers();

        status::send($code);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');

        if ($method !== 'HEAD') {
            echo json_encode($body);
        }

        return true;
    }

    /**
     * A requisição é o GET (ou HEAD) /up, e o projeto não tem rota própria para ele?
     *
     * @param array<string, array<string, array<string, mixed>>> $routes As rotas do router (get_routes()).
     */
    public static function handles(string $method, string $path, array $routes): bool
    {
        if (!in_array($method, ['GET', 'HEAD'], true) || $path !== self::PATH) {
            return false;
        }

        foreach ($routes['GET'] ?? [] as $route) {
            if (trim((string) ($route['uri'] ?? ''), '/') === trim(self::PATH, '/')) {
                return false;
            }
        }

        return true;
    }

    /**
     * Código e corpo da resposta.
     *
     * @return array{0: int, 1: array<string, string>}
     */
    public static function response(): array
    {
        $database = self::database();

        if ($database === null) {
            return [200, ['status' => 'ok']];
        }

        if ($database !== true) {
            return [503, ['status' => 'down', 'database' => 'falhou']];
        }

        return [200, ['status' => 'ok', 'database' => 'ok']];
    }

    /**
     * O banco responde? true quando sim, a mensagem de erro quando não, e null quando o
     * projeto não usa banco (system.database.default vazio). Também usado pelo about.
     */
    public static function database(): bool|string|null
    {
        if ((string) config('system.database.default') === '') {
            return null;
        }

        try {
            connection::pdo()->query('SELECT 1');

            return true;
        } catch (\Throwable $e) {
            // A conexão embrulha o erro do PDO; a mensagem útil é a dele.
            return ($e->getPrevious() ?? $e)->getMessage();
        }
    }

    /** Sessão aberta só para esta requisição (sem cookie): apaga o arquivo e o cookie. */
    private static function forget_new_session(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE || isset($_COOKIE[session_name()])) {
            return;
        }

        session_destroy();

        if (!headers_sent()) {
            header_remove('Set-Cookie');
        }
    }
}
