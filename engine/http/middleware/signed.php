<?php

namespace MUCRM\engine\http\middleware;

use MUCRM\engine\http\status;
use MUCRM\engine\support\url_signer;

/**
 * Middleware signed: a rota só abre por uma URL assinada (to('rota')->signed()) e dentro
 * do prazo. Link adulterado ou vencido volta 403.
 *
 *   uri::get('/newsletter/{customer}/sair', [newsletter_handler::class, 'leave'])
 *       ->name('newsletter.leave')
 *       ->middleware('signed');
 *
 *   // no e-mail:
 *   to('newsletter.leave', ['customer' => $customer->id])->signed();          // sem prazo
 *   to('orders.approve', ['order' => $order->id])->signed(60 * 24);          // 24 horas
 */
class signed extends middleware
{
    protected string $alias = 'signed';

    public function handle(): bool
    {
        $result = url_signer::check_request();

        if ($result === true) {
            return true;
        }

        self::reject($result === 'expired' ? 'Este link expirou.' : 'Link inválido.');

        return false;
    }

    /**
     * Resposta 403: JSON na API e em pedidos JSON, a página de erro no site.
     */
    private static function reject(string $message): void
    {
        $path      = \MUCRM\engine\support\url_manager::request_path();
        $wantsJson = $path === '/api' || str_starts_with($path, '/api/')
            || (function_exists('request') && request()->expects_json());

        if (!\MUCRM\engine\http\headers::sent()) {
            status::send(403);

            if ($wantsJson) {
                \MUCRM\engine\http\headers::set('Content-Type: application/json; charset=UTF-8');
            }
        }

        if ($wantsJson) {
            echo json_encode(['message' => $message], JSON_UNESCAPED_UNICODE);

            return;
        }

        echo \MUCRM\engine\template\view::render_error(403, ['error' => 403, 'message' => $message]);
    }
}
