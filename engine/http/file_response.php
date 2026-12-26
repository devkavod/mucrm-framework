<?php

namespace MUCRM\engine\http;

use MUCRM\engine\support\uploaded_file;

/**
 * Sends a file from the server without loading it into memory: reads it in 64 KB chunks.
 *
 *   return res()->download($path, 'invoice-0042.pdf');   // download (attachment)
 *   return res()->file($path);                          // open in the browser (inline)
 *
 * Accepts Range (one range): the browser resumes a stopped download, and a PDF or
 * video player jumps to the part it needs (206 Partial Content). A range outside the
 * file returns 416. HEAD sends only the headers.
 */
final class file_response implements responsable
{
    /** Size of each chunk read and sent. */
    private const CHUNK = 65536;

    /**
     * File types this class can send but uploads do not accept (uploaded_file). Here the file
     * belongs to the server, not to someone who uploaded it.
     */
    private const EXTRA_TYPES = [
        'jpeg' => 'image/jpeg',
        'xml'  => 'application/xml',
        'json' => 'application/json',
        'html' => 'text/html',
        'htm'  => 'text/html',
        'svg'  => 'image/svg+xml',
        'md'   => 'text/markdown',
        'ics'  => 'text/calendar',
    ];

    private string $path;
    private string $name;
    private string $disposition;
    private int $status;

    /** @var array<string, string> */
    private array $headers;

    /**
     * @param string                $path        Path of the file on the server.
     * @param string|null           $name        Name the user sees (default: the file name).
     * @param array<string, string> $headers     Extra headers (they win over the computed ones).
     * @param string                $disposition 'attachment' (download) or 'inline' (open).
     */
    public function __construct(string $path, ?string $name = null, array $headers = [], string $disposition = 'attachment', int $status = 200)
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new \RuntimeException('Arquivo para download não encontrado: ' . basename($path) . '.');
        }

        if (!in_array($disposition, ['attachment', 'inline'], true)) {
            throw new \InvalidArgumentException("Disposition inválido: [{$disposition}]. Use attachment ou inline.");
        }

        $this->path        = $path;
        $this->name        = $name !== null && $name !== '' ? $name : basename($path);
        $this->disposition = $disposition;
        $this->headers     = $headers;
        $this->status      = $status;
    }

    /**
     * Status, headers, and the file range for this request.
     *
     * @param array<string, mixed> $server $_SERVER (or another one, in tests).
     * @return array{status: int, headers: array<string, string>, start: int, length: int}
     */
    public function prepare(array $server): array
    {
        clearstatcache(true, $this->path);

        $size     = (int) filesize($this->path);
        $modified = (int) filemtime($this->path);
        $etag     = '"' . dechex($modified) . '-' . dechex($size) . '"';

        $headers = [
            'Content-Type'           => self::mime_for($this->name, $this->path),
            'Content-Disposition'    => self::disposition($this->disposition, $this->name),
            'Accept-Ranges'          => 'bytes',
            'Last-Modified'          => gmdate('D, d M Y H:i:s', $modified) . ' GMT',
            'ETag'                   => $etag,
            'Cache-Control'          => 'private, max-age=0, must-revalidate',
            'X-Content-Type-Options' => 'nosniff',
        ];

        $status = $this->status;
        $start  = 0;
        $length = $size;

        $range = self::range((string) ($server['HTTP_RANGE'] ?? ''), $size);

        // If-Range: send only the part when the browser already has the start of this same file.
        $ifRange = trim((string) ($server['HTTP_IF_RANGE'] ?? ''));

        if ($ifRange !== '' && $ifRange !== $etag && strtotime($ifRange) !== $modified) {
            $range = null;
        }

        if ($range === false) {
            $status                   = 416;
            $length                   = 0;
            $headers['Content-Range'] = "bytes */{$size}";
        } elseif ($range !== null && $status === 200) {
            [$start, $end]            = $range;
            $status                   = 206;
            $length                   = $end - $start + 1;
            $headers['Content-Range'] = "bytes {$start}-{$end}/{$size}";
        }

        $headers['Content-Length'] = (string) $length;

        foreach ($this->headers as $key => $value) {
            $headers[$key] = $value;
        }

        return ['status' => $status, 'headers' => $headers, 'start' => $start, 'length' => $length];
    }

    /** Status this response would have without Range. */
    public function status(): int
    {
        return $this->status;
    }

    /** Name the user sees. */
    public function name(): string
    {
        return $this->name;
    }

    /** Path of the file on the server. */
    public function path(): string
    {
        return $this->path;
    }

    /** Sends the status, headers, and the file (or only the requested range). */
    public function send(): void
    {
        $plan = $this->prepare($_SERVER);

        // Release the session lock: during a big download, the visitor's other tabs keep working.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        // Anything already printed (a space, a notice) would corrupt the file.
        if (PHP_SAPI !== 'cli') {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
        }

        if (!headers::sent()) {
            status::send($plan['status']);

            foreach ($plan['headers'] as $key => $value) {
                headers::set($key . ': ' . $value);
            }
        }

        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'HEAD' || $plan['length'] === 0) {
            return;
        }

        $this->send_bytes($plan['start'], $plan['length']);
    }

    /**
     * Prints $length bytes from $start, in chunks.
     */
    public function send_bytes(int $start, int $length): void
    {
        $handle = fopen($this->path, 'rb');

        if ($handle === false) {
            throw new \RuntimeException('Não foi possível abrir ' . basename($this->path) . '.');
        }

        try {
            if ($start > 0) {
                fseek($handle, $start);
            }

            while ($length > 0 && !feof($handle)) {
                $chunk = fread($handle, min(self::CHUNK, $length));

                if ($chunk === false || $chunk === '') {
                    break;
                }

                echo $chunk;
                $length -= strlen($chunk);

                if (PHP_SAPI !== 'cli') {
                    flush();
                }

                // The user closed the tab: stop reading the disk.
                if (connection_aborted()) {
                    break;
                }
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * Content-Disposition header, which tells the browser the file name. The name goes without
     * accents (for older browsers) and in UTF-8 (RFC 6266).
     *
     *   disposition('attachment', 'Relatório março.csv')
     *   → attachment; filename="Relatorio marco.csv"; filename*=UTF-8''Relat%C3%B3rio%20mar%C3%A7o.csv
     */
    public static function disposition(string $type, string $name): string
    {
        // Line breaks, quotes, slashes, and control characters do not go into the header.
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F"\\\\\/]+/u', '', $name));

        if ($name === '') {
            return $type;
        }

        $ascii = function_exists('transliterator_transliterate')
            ? (string) \transliterator_transliterate('Any-Latin; Latin-ASCII', $name)
            : strtr($name, \MUCRM\engine\support\str::LATIN_ASCII);

        $ascii = (string) preg_replace('/[^\x20-\x7E]/', '_', $ascii);
        $ascii = str_replace('%', '_', $ascii);

        $header = $type . '; filename="' . $ascii . '"';

        if ($ascii !== $name) {
            $header .= "; filename*=UTF-8''" . rawurlencode($name);
        }

        return $header;
    }

    /**
     * Content-Type found by the extension of the name or, when it is unknown, by the file content.
     */
    public static function mime_for(string $name, ?string $path = null): string
    {
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $mime      = uploaded_file::MIME_BY_EXTENSION[$extension] ?? self::EXTRA_TYPES[$extension] ?? null;

        if ($mime === null && $path !== null && function_exists('finfo_open')) {
            $finfo    = finfo_open(FILEINFO_MIME_TYPE);
            $detected = $finfo ? finfo_file($finfo, $path) : false;

            $mime = is_string($detected) && $detected !== '' ? $detected : null;
        }

        $mime ??= 'application/octet-stream';

        if (str_starts_with($mime, 'text/') || in_array($mime, ['application/json', 'application/xml', 'image/svg+xml'], true)) {
            $mime .= '; charset=UTF-8';
        }

        return $mime;
    }

    /**
     * Reads the Range header (the part of the file the browser asked for). null: the whole file;
     * false: a part that does not exist (416); [start, end]: first and last byte.
     *
     * Several ranges ('0-10,20-30') are rare: the whole file is sent.
     *
     * @return array{0: int, 1: int}|false|null
     */
    public static function range(string $header, int $size): array|false|null
    {
        $header = trim($header);

        if ($header === '' || !preg_match('/^bytes=\s*(\d*)\s*-\s*(\d*)\s*$/i', $header, $match)) {
            return null;
        }

        [, $first, $last] = $match;

        if ($first === '' && $last === '') {
            return null;
        }

        if ($size === 0) {
            return false;
        }

        // 'bytes=-500': the last 500 bytes.
        if ($first === '') {
            $suffix = (int) $last;

            if ($suffix === 0) {
                return false;
            }

            return [max(0, $size - $suffix), $size - 1];
        }

        $start = (int) $first;
        $end   = $last === '' ? $size - 1 : min((int) $last, $size - 1);

        if ($start >= $size || $start > $end) {
            return false;
        }

        return [$start, $end];
    }
}
