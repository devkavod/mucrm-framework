<?php

namespace MUCRM\engine\http\middleware;

use MUCRM\engine\http\status;
use MUCRM\engine\support\url_signer;

/**
 * Middleware signed: the route opens only through a signed URL (to('route')->signed())
 * and within the deadline. A tampered or expired link returns 403.
 *
 *   uri::get('/newsletter/{customer}/leave', [newsletter_handler::class, 'leave'])
 *       ->name('newsletter.leave')
 *       ->middleware('signed');
 *
 *   // in the email:
 *   to('newsletter.leave', ['customer' => $customer->id])->signed();          // no expiry
 *   to('orders.approve', ['order' => $order->id])->signed(60 * 24);          // 24 hours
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
     * 403 response: JSON on the API and on JSON requests, the error page on the site.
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
