<?php

namespace MUCRM\engine\support;

/**
 * Class asset_guard
 *
 * Responsável por proteger a aplicação contra o processamento indevido de arquivos estáticos.
 * Intercepta a requisição antes do roteamento para garantir que arquivos de assets
 * não sejam tratados como rotas dinâmicas.
 *
 * @package App\mucrm\engine\support
 */
class asset_guard
{
    /**
     * Lista categorizada de extensões de arquivos conhecidas.
     *
     * @var array<string, array<int, string>>
     */
    protected static array $extensions = [
        'web'    => ['css', 'js', 'map', 'scss'],
        'images' => ['jpg', 'jpeg', 'png', 'gif', 'svg', 'webp', 'ico'],
        'fonts'  => ['woff', 'woff2', 'ttf', 'otf'],
        'docs'   => ['pdf', 'doc', 'docx', 'zip', 'rar'],
    ];

    private static ?array $flattened = null;

    /**
     * Valida o caminho da requisição.
     *
     * Caso o caminho termine em uma das extensões protegidas, o script interrompe
     * a execução com um erro 404. Isso evita que o roteador consuma memória
     * tentando processar arquivos que não existem ou que são estáticos.
     *
     * @param string $path O caminho (uri) da requisição atual.
     *
     * @return void
     */
    public static function enforce(string $path): void
    {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        if (empty($extension)) {
            return;
        }

        if (self::$flattened === null) {
            self::$flattened = array_merge(...array_values(self::$extensions));
        }

        if (in_array($extension, self::$flattened)) {
            http_response_code(404);

            exit;
        }
    }
}
