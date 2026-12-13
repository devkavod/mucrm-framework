<?php

namespace MUCRM\engine\http\middleware;

use MUCRM\engine\http\cors as policy;

/**
 * Middleware cors: aplica a política de config/cors.php numa rota que não está em
 * 'paths' (os caminhos de 'paths' o kernel já atende sozinho, inclusive o preflight).
 *
 *   uri::get('/catalogo.json', [catalog_handler::class, 'index'])->middleware('cors');
 *
 * O preflight (OPTIONS) só chega aqui se houver rota OPTIONS; para não precisar dela,
 * coloque o caminho em 'paths'.
 */
class cors extends middleware
{
    protected string $alias = 'cors';

    public function handle(): bool
    {
        $result = policy::resolve($_SERVER, null, true);

        if ($result === null) {
            return true;
        }

        // Preflight respondido: não segue para o handler.
        return !policy::emit($result);
    }
}
