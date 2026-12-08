<?php

namespace MUCRM\engine\foundation;

use MUCRM\engine\support\url_manager;

/**
 * Entrega os assets de temas e módulos, que moram fora de public/:
 *
 *   /themes/{tema}/assets/css/site.css  → themes/{tema}/assets/css/site.css
 *   /modules/{módulo}/assets/app.js     → app/modules/{módulo}/views/assets/app.js
 *
 * Só atende extensões de asset (css, js, imagens, fontes, áudio e vídeo) e nunca sai da
 * pasta assets do tema ou do módulo. Assim um tema novo funciona só de soltar a pasta em
 * themes/, sem comando nenhum.
 *
 * Em produção, "php mucrm assets:publish" copia esses arquivos para public/themes e
 * public/modules: o servidor web passa a entregá-los direto e o PHP nem é chamado.
 */
final class asset_server
{
    /** Extensão => Content-Type. */
    private const TYPES = [
        'css'   => 'text/css; charset=UTF-8',
        'js'    => 'text/javascript; charset=UTF-8',
        'mjs'   => 'text/javascript; charset=UTF-8',
        'map'   => 'application/json; charset=UTF-8',
        'json'  => 'application/json; charset=UTF-8',
        'png'   => 'image/png',
        'jpg'   => 'image/jpeg',
        'jpeg'  => 'image/jpeg',
        'gif'   => 'image/gif',
        'webp'  => 'image/webp',
        'avif'  => 'image/avif',
        'svg'   => 'image/svg+xml',
        'ico'   => 'image/x-icon',
        'woff'  => 'font/woff',
        'woff2' => 'font/woff2',
        'ttf'   => 'font/ttf',
        'otf'   => 'font/otf',
        'eot'   => 'application/vnd.ms-fontobject',
        'mp3'   => 'audio/mpeg',
        'ogg'   => 'audio/ogg',
        'wav'   => 'audio/wav',
        'mp4'   => 'video/mp4',
        'webm'  => 'video/webm',
    ];

    /**
     * Responde a requisição atual quando ela é de um asset de tema ou módulo e devolve
     * true (o kernel encerra). Devolve false para qualquer outra URL.
     *
     * @param string $base_path Raiz do projeto.
     */
    public static function serve(string $base_path): bool
    {
        if (PHP_SAPI === 'cli') {
            return false;
        }

        $relative = self::source(url_manager::request_path());

        if ($relative === null) {
            return false;
        }

        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $file   = self::file($base_path, $relative);

        if ($file === null || !in_array($method, ['GET', 'HEAD'], true)) {
            http_response_code($file === null ? 404 : 405);

            return true;
        }

        self::send($file, $method === 'HEAD');

        return true;
    }

    /**
     * Caminho do arquivo-fonte, relativo à raiz do projeto, para uma URL de asset:
     * '/themes/default/assets/app.css' → 'themes/default/assets/app.css'.
     * null quando a URL não é de asset de tema ou módulo.
     */
    public static function source(string $path): ?string
    {
        if (preg_match('#^/themes/([A-Za-z0-9_\-]+)/assets/(.+)$#', $path, $match)) {
            return 'themes/' . $match[1] . '/assets/' . $match[2];
        }

        if (preg_match('#^/modules/([A-Za-z0-9_]+)/assets/(.+)$#', $path, $match)) {
            return 'app/modules/' . $match[1] . '/views/assets/' . $match[2];
        }

        return null;
    }

    /**
     * Caminho absoluto do arquivo, ou null se ele não existe, não é um tipo de asset
     * ou tenta sair da pasta assets ('..', links para fora).
     */
    public static function file(string $base_path, string $relative): ?string
    {
        $extension = strtolower(pathinfo($relative, PATHINFO_EXTENSION));

        if (!isset(self::TYPES[$extension]) || str_contains($relative, "\0") || str_contains($relative, '\\')) {
            return null;
        }

        foreach (explode('/', $relative) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return null;
            }
        }

        // Pasta assets do tema ou do módulo: o arquivo tem que ficar dentro dela.
        $root   = preg_replace('#^((?:themes/[^/]+|app/modules/[^/]+/views)/assets)/.*$#', '$1', $relative);
        $folder = realpath(rtrim($base_path, '/\\') . '/' . $root);
        $file   = realpath(rtrim($base_path, '/\\') . '/' . $relative);

        if ($folder === false || $file === false || !is_file($file)) {
            return null;
        }

        if (!str_starts_with($file, $folder . DIRECTORY_SEPARATOR)) {
            return null;
        }

        return $file;
    }

    /** Content-Type pela extensão do arquivo. */
    public static function type(string $file): string
    {
        return self::TYPES[strtolower(pathinfo($file, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
    }

    /** Envia o arquivo com cache de navegador (ETag e Last-Modified, responde 304). */
    private static function send(string $file, bool $head): void
    {
        $modified = (int) filemtime($file);
        $size     = (int) filesize($file);
        $etag     = '"' . dechex($modified) . '-' . dechex($size) . '"';

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        header('Cache-Control: public, max-age=3600');
        header('ETag: ' . $etag);
        header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $modified) . ' GMT');
        header('X-Content-Type-Options: nosniff');

        $match = trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));
        $since = strtotime((string) ($_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? ''));

        if ($match === $etag || ($match === '' && $since !== false && $since >= $modified)) {
            http_response_code(304);

            return;
        }

        header('Content-Type: ' . self::type($file));
        header('Content-Length: ' . $size);

        if (!$head) {
            readfile($file);
        }
    }
}
