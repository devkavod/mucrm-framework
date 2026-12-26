<?php

namespace MUCRM\engine\foundation;

use MUCRM\engine\support\url_manager;

/**
 * Serves theme and module assets, which live outside public/:
 *
 *   /themes/{theme}/assets/css/site.css  → themes/{theme}/assets/css/site.css
 *   /modules/{module}/assets/app.js      → app/modules/{module}/views/assets/app.js
 *
 * Only asset extensions (css, js, images, fonts, audio, and video), and never
 * outside the theme or module assets folder. A new theme works by dropping the
 * folder into themes/, with no command.
 *
 * In production, "php mucrm assets:publish" copies those files to public/themes
 * and public/modules: the web server serves them directly and PHP is not called.
 */
final class asset_server
{
    /** Extension => Content-Type. */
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
     * Answers the current request when it is a theme or module asset and returns
     * true (the kernel stops). Returns false for any other URL.
     *
     * @param string $base_path Project root.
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
     * Source file path, relative to the project root, for an asset URL:
     * '/themes/default/assets/app.css' → 'themes/default/assets/app.css'.
     * null when the URL is not a theme or module asset.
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
     * Absolute file path, or null if it does not exist, is not an asset type,
     * or tries to leave the assets folder ('..', links pointing outside).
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

        // Theme or module assets folder: the file has to stay inside it.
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

    /** Content-Type from the file extension. */
    public static function type(string $file): string
    {
        return self::TYPES[strtolower(pathinfo($file, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
    }

    /** Sends the file and lets the browser keep a copy; when the copy is still good, answers 304. */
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
