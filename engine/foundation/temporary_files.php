<?php

namespace MUCRM\engine\foundation;

use MUCRM\engine\http\file_response;
use MUCRM\engine\http\status;
use MUCRM\engine\support\storage;
use MUCRM\engine\support\url_manager;
use MUCRM\engine\support\url_signer;

/**
 * Opens the links created by storage::temporary_url() for files on this server's disks:
 *
 *   GET /_files/{disk}/{path}?expires=...&signature=...[&download=name.pdf]
 *
 * The kernel calls this before the router. Wrong signature or expired link: 403.
 * Files on S3 do not come through here: their link goes straight to S3.
 */
final class temporary_files
{
    public const PATH = '/_files';

    /**
     * Answers the link and returns true; false when the request is something else.
     */
    public static function intercept(): bool
    {
        $path = url_manager::request_path();

        if (!str_starts_with($path, self::PATH . '/')) {
            return false;
        }

        [$code, $response] = self::resolve($_SERVER);

        if ($response !== null) {
            $response->send();

            return true;
        }

        if (!\MUCRM\engine\http\headers::sent()) {
            status::send($code);
            \MUCRM\engine\http\headers::set('Content-Type: text/plain; charset=UTF-8');
            \MUCRM\engine\http\headers::set('Cache-Control: no-store');
        }

        echo $code === 403 ? 'Link inválido ou expirado.' : 'Arquivo não encontrado.';

        return true;
    }

    /**
     * Decides the response: [200, file_response] or [403|404|405, null].
     *
     * @param array<string, mixed> $server
     * @return array{0: int, 1: file_response|null}
     */
    public static function resolve(array $server, ?int $now = null): array
    {
        $method = strtoupper((string) ($server['REQUEST_METHOD'] ?? 'GET'));

        if ($method !== 'GET' && $method !== 'HEAD') {
            return [405, null];
        }

        // Check the signature before the disk: a changed link must not reveal whether the file exists.
        if (url_signer::check_request($server, $now) !== true) {
            return [403, null];
        }

        // Path as the browser sent it: each part is decoded only once, below.
        $raw  = (string) parse_url((string) ($server['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        $base = url_manager::base_path($server);

        if ($base !== '' && str_starts_with($raw, $base . '/')) {
            $raw = substr($raw, strlen($base));
        }

        if (!str_starts_with($raw, self::PATH . '/')) {
            return [404, null];
        }

        $relative = substr($raw, strlen(self::PATH) + 1);
        $segments = array_map('rawurldecode', explode('/', $relative));
        $disk     = array_shift($segments);
        $file     = implode('/', $segments);

        if ($disk === null || $disk === '' || $file === '') {
            return [404, null];
        }

        try {
            $absolute = storage::local_file($file, $disk);
        } catch (\InvalidArgumentException) {
            return [404, null];
        }

        if ($absolute === null) {
            return [404, null];
        }

        parse_str((string) parse_url((string) ($server['REQUEST_URI'] ?? ''), PHP_URL_QUERY), $query);

        $download = isset($query['download']) && is_string($query['download']) ? $query['download'] : '';
        $name     = $download !== '' ? $download : basename($file);

        // HTML, SVG and XML sent by users could run scripts on the site (XSS): download, never open.
        $mime   = file_response::mime_for(basename($file), $absolute);
        $inline = $download === '' && !preg_match('~^(text/html|application/xhtml\+xml|image/svg\+xml|text/xml|application/xml)~', $mime);

        return [200, new file_response($absolute, $name, [], $inline ? 'inline' : 'attachment')];
    }
}
