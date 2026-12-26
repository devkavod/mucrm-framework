<?php

namespace MUCRM\engine\support;

/**
 * Sends, reads, and deletes files in S3, Amazon's file storage, without installing the Amazon
 * package: only curl and aws_signature. Also works with compatible services (Cloudflare R2,
 * DigitalOcean Spaces, Backblaze B2, MinIO).
 *
 * Used by storage when the disk has 'driver' => 's3'; you do not need to instantiate it.
 */
final class s3_client
{
    private string $key;
    private string $secret;
    private string $region;
    private string $bucket;
    private ?string $endpoint;
    private bool $pathStyle;
    private ?string $acl;

    /**
     * @param array<string, mixed> $config key, secret, region, bucket, and optionally
     *                                     endpoint, path_style, and acl ('public-read').
     */
    public function __construct(array $config)
    {
        foreach (['key', 'secret', 'bucket'] as $required) {
            if (empty($config[$required])) {
                throw new \InvalidArgumentException("Disco S3 sem '{$required}' em config/storage.php.");
            }
        }

        $this->key      = (string) $config['key'];
        $this->secret   = (string) $config['secret'];
        $this->region   = (string) ($config['region'] ?? 'us-east-1') ?: 'us-east-1';
        $this->bucket   = (string) $config['bucket'];
        $this->endpoint = !empty($config['endpoint']) ? rtrim((string) $config['endpoint'], '/') : null;
        $this->acl      = !empty($config['acl']) ? (string) $config['acl'] : null;

        // A custom endpoint (MinIO, R2, ...) uses /bucket/file; AWS uses bucket.s3...amazonaws.com.
        $this->pathStyle = (bool) ($config['path_style'] ?? $this->endpoint !== null);
    }

    /**
     * Sends the file.
     *
     * @throws \RuntimeException When S3 refuses it.
     */
    public function put(string $path, string $body, string $contentType = 'application/octet-stream'): void
    {
        $headers = ['content-type' => $contentType];

        if ($this->acl !== null) {
            $headers['x-amz-acl'] = $this->acl;
        }

        [$status, $response] = $this->send('PUT', $path, $body, $headers);

        if ($status !== 200) {
            throw new \RuntimeException("S3 recusou o envio de {$path} (HTTP {$status}): " . self::error_message($response));
        }
    }

    /**
     * Returns the contents of the file, or null when it does not exist.
     */
    public function get(string $path): ?string
    {
        [$status, $response] = $this->send('GET', $path);

        if ($status === 404) {
            return null;
        }

        if ($status !== 200) {
            throw new \RuntimeException("S3 recusou a leitura de {$path} (HTTP {$status}): " . self::error_message($response));
        }

        return $response;
    }

    /**
     * Tells whether the file exists.
     */
    public function exists(string $path): bool
    {
        [$status] = $this->send('HEAD', $path);

        if ($status === 200 || $status === 404) {
            return $status === 200;
        }

        throw new \RuntimeException("S3 recusou a consulta de {$path} (HTTP {$status}).");
    }

    /**
     * Deletes the file (S3 answers 204 even when it did not exist).
     */
    public function delete(string $path): bool
    {
        [$status, $response] = $this->send('DELETE', $path);

        if ($status !== 204 && $status !== 200) {
            throw new \RuntimeException("S3 recusou apagar {$path} (HTTP {$status}): " . self::error_message($response));
        }

        return true;
    }

    /**
     * Returns the address of the file. It opens in the browser only when the bucket or the file
     * is public ('acl' => 'public-read').
     */
    public function url(string $path): string
    {
        [$base, , $uri] = $this->target($path);

        return $base . $uri;
    }

    /**
     * Creates a presigned link: opens the private file until it expires; after that S3 answers 403.
     *
     * @param int                   $seconds Lifetime (up to 7 days).
     * @param array<string, string> $params  Response parameters signed along with it, for example
     *                                       ['response-content-disposition' => 'attachment; ...'].
     */
    public function temporary_url(string $path, int $seconds, array $params = [], ?int $time = null): string
    {
        [$base, $host, $uri] = $this->target($path);

        $query = aws_signature::presigned_query(
            $this->key,
            $this->secret,
            $this->region,
            's3',
            'GET',
            $host,
            $uri,
            $params,
            $seconds,
            $time ?? time()
        );

        return $base . $uri . '?' . $query;
    }

    /**
     * Returns the file as a stream (read piece by piece), without loading it all into memory: it
     * is downloaded to a temporary file, and only up to 2 MB stay in memory.
     * null when it does not exist.
     *
     * @return resource|null
     */
    public function read_stream(string $path)
    {
        $stream = fopen('php://temp/maxmemory:2097152', 'w+b');

        [$status] = $this->send('GET', $path, '', [], $stream);

        if ($status === 404) {
            fclose($stream);

            return null;
        }

        if ($status !== 200) {
            rewind($stream);
            $body = (string) stream_get_contents($stream, 4096);
            fclose($stream);

            throw new \RuntimeException("S3 recusou a leitura de {$path} (HTTP {$status}): " . self::error_message($body));
        }

        rewind($stream);

        return $stream;
    }

    /**
     * Builds the header that proves to S3 who is asking (AWS Signature V4).
     *
     * @param array<string, string> $headers Signed headers (host, x-amz-date, and x-amz-content-sha256 included).
     * @param string                $uri     Path, already encoded for a URL (/bucket/folder/file.webp).
     * @param string                $query   Query string from canonical_query() ('' when there is none).
     */
    public function authorization(string $method, string $uri, string $query, array $headers, string $payloadHash, int $time): string
    {
        return aws_signature::authorization($this->key, $this->secret, $this->region, 's3', $method, $uri, $query, $headers, $payloadHash, $time);
    }

    /**
     * Signs and sends the request.
     *
     * @param array<string, string> $headers
     * @param resource|null         $sink    Writes the response body here instead of returning it.
     * @return array{0: int, 1: string} HTTP status and response body ('' with $sink).
     */
    private function send(string $method, string $path, string $body = '', array $headers = [], $sink = null): array
    {
        [$base, $host, $uri] = $this->target($path);

        $time        = time();
        $payloadHash = hash('sha256', $body);

        $headers['host']                 = $host;
        $headers['x-amz-date']           = gmdate('Ymd\THis\Z', $time);
        $headers['x-amz-content-sha256'] = $payloadHash;
        $headers['authorization']        = $this->authorization($method, $uri, '', $headers, $payloadHash, $time);

        $lines = [];

        foreach ($headers as $name => $value) {
            $lines[] = "{$name}: {$value}";
        }

        $curl = curl_init($base . $uri);

        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_HTTPHEADER     => $lines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => 60,
            CURLOPT_NOBODY         => $method === 'HEAD',
        ]);

        if ($method === 'PUT') {
            curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
        }

        if ($sink !== null) {
            curl_setopt($curl, CURLOPT_FILE, $sink);
        }

        $response = curl_exec($curl);
        $status   = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error    = curl_error($curl);

        if ($response === false) {
            throw new \RuntimeException("Falha de conexão com o S3: {$error}");
        }

        return [$status, $sink !== null ? '' : (string) $response];
    }

    /**
     * Works out the address of the file.
     *
     * @return array{0: string, 1: string, 2: string} Start of the URL, host, and encoded path.
     */
    private function target(string $path): array
    {
        $key = implode('/', array_map('rawurlencode', explode('/', ltrim($path, '/'))));

        if ($this->endpoint !== null) {
            $scheme = parse_url($this->endpoint, PHP_URL_SCHEME) ?: 'https';
            $host   = (string) parse_url($this->endpoint, PHP_URL_HOST);
            $port   = parse_url($this->endpoint, PHP_URL_PORT);
            $host  .= $port ? ':' . $port : '';
        } else {
            $scheme = 'https';
            $host   = $this->region === 'us-east-1' ? 's3.amazonaws.com' : "s3.{$this->region}.amazonaws.com";
        }

        if ($this->pathStyle) {
            return ["{$scheme}://{$host}", $host, '/' . rawurlencode($this->bucket) . '/' . $key];
        }

        $host = "{$this->bucket}.{$host}";

        return ["{$scheme}://{$host}", $host, '/' . $key];
    }

    /**
     * Takes the error message out of the S3 answer (<Message>...</Message>).
     */
    private static function error_message(string $response): string
    {
        if (preg_match('~<Message>(.*?)</Message>~s', $response, $match)) {
            return $match[1];
        }

        return mb_substr(trim($response), 0, 200);
    }
}
