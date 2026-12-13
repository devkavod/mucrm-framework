<?php

namespace MUCRM\engine\http;

use MUCRM\engine\support\uploaded_file;

/**
 * Entrega um arquivo do servidor sem carregá-lo na memória: lê em blocos de 64 KB.
 *
 *   return res()->download($caminho, 'fatura-0042.pdf');   // baixar (attachment)
 *   return res()->file($caminho);                         // abrir no navegador (inline)
 *
 * Aceita Range (um intervalo): o navegador retoma um download parado e o leitor de PDF
 * ou vídeo pula para o trecho que precisa (206 Partial Content). Intervalo fora do
 * arquivo volta 416. HEAD manda só os cabeçalhos.
 */
final class file_response implements responsable
{
    /** Tamanho do bloco lido e enviado por vez. */
    private const CHUNK = 65536;

    /**
     * Tipos de download que não estão na lista de upload (uploaded_file), onde ficam de
     * fora de propósito: aqui o arquivo é do servidor, não de quem enviou.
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
     * @param string                $path        Caminho do arquivo no servidor.
     * @param string|null           $name        Nome que o usuário vê (padrão: o nome do arquivo).
     * @param array<string, string> $headers     Cabeçalhos extras (vencem os calculados).
     * @param string                $disposition 'attachment' (baixar) ou 'inline' (abrir).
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
     * Status, cabeçalhos e o trecho do arquivo para esta requisição.
     *
     * @param array<string, mixed> $server $_SERVER (ou outro, nos testes).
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

        // If-Range: só usa o intervalo se o arquivo for o mesmo que o navegador já tem.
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

    /** Status que esta resposta teria sem Range. */
    public function status(): int
    {
        return $this->status;
    }

    /** Nome que o usuário vê. */
    public function name(): string
    {
        return $this->name;
    }

    /** Caminho do arquivo no servidor. */
    public function path(): string
    {
        return $this->path;
    }

    /** Envia status, cabeçalhos e o arquivo (ou só o trecho pedido). */
    public function send(): void
    {
        $plan = $this->prepare($_SERVER);

        // Algo já impresso antes (espaço, aviso) corromperia o arquivo.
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
     * Imprime $length bytes a partir de $start, em blocos.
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

                // Usuário fechou a aba: para de ler o disco.
                if (connection_aborted()) {
                    break;
                }
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * Content-Disposition com o nome em ASCII (navegadores antigos) e em UTF-8 (RFC 6266).
     *
     *   disposition('attachment', 'Relatório março.csv')
     *   → attachment; filename="Relatorio marco.csv"; filename*=UTF-8''Relat%C3%B3rio%20mar%C3%A7o.csv
     */
    public static function disposition(string $type, string $name): string
    {
        // Quebra de linha, aspas, barras e controles não entram no cabeçalho.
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
     * Content-Type pelo nome mostrado ou, sem extensão conhecida, pelo conteúdo.
     */
    public static function mime_for(string $name, ?string $path = null): string
    {
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $mime      = uploaded_file::MIME_BY_EXTENSION[$extension] ?? self::EXTRA_TYPES[$extension] ?? null;

        if ($mime === null && $path !== null && function_exists('finfo_open')) {
            $finfo    = finfo_open(FILEINFO_MIME_TYPE);
            $detected = $finfo ? finfo_file($finfo, $path) : false;

            if ($finfo) {
                finfo_close($finfo);
            }

            $mime = is_string($detected) && $detected !== '' ? $detected : null;
        }

        $mime ??= 'application/octet-stream';

        if (str_starts_with($mime, 'text/') || in_array($mime, ['application/json', 'application/xml', 'image/svg+xml'], true)) {
            $mime .= '; charset=UTF-8';
        }

        return $mime;
    }

    /**
     * Lê o cabeçalho Range. null: sem intervalo (arquivo inteiro); false: intervalo
     * impossível (416); [início, fim]: o trecho.
     *
     * Vários intervalos ('0-10,20-30') são raros: o arquivo vai inteiro.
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

        // 'bytes=-500': os últimos 500 bytes.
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
