<?php

namespace MUCRM\engine\support;

/**
 * Cliente S3 mínimo (PUT, GET, HEAD, DELETE de objetos), sem SDK: só curl e a
 * assinatura AWS Signature V4. Funciona com AWS S3 e serviços compatíveis
 * (Cloudflare R2, DigitalOcean Spaces, Backblaze B2, MinIO).
 *
 * Usado pelo storage quando o disco tem 'driver' => 's3'; não precisa instanciar.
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
     * @param array<string, mixed> $config key, secret, region, bucket e, opcionais,
     *                                     endpoint, path_style e acl ('public-read').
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

        // Endpoint próprio (MinIO, R2...) usa /bucket/arquivo; a AWS usa bucket.s3...amazonaws.com.
        $this->pathStyle = (bool) ($config['path_style'] ?? $this->endpoint !== null);
    }

    /**
     * Envia o arquivo.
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
     * Conteúdo do arquivo, ou null se não existir.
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
     * O arquivo existe?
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
     * Apaga o arquivo (S3 responde 204 mesmo se ele não existia).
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
     * Endereço do objeto no bucket (público só se o bucket ou o ACL permitirem).
     */
    public function url(string $path): string
    {
        [$base, , $uri] = $this->target($path);

        return $base . $uri;
    }

    /**
     * Link pré-assinado: abre o arquivo privado até o prazo; depois o S3 responde 403.
     *
     * @param int                   $seconds Validade (até 7 dias).
     * @param array<string, string> $params  Parâmetros de resposta assinados junto, ex.:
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
     * O arquivo como stream, sem carregar na memória: o download vai para um arquivo
     * temporário (php://temp guarda até 2 MB na memória e o resto em disco).
     * null se não existir.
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
     * Cabeçalho Authorization da AWS Signature V4.
     *
     * @param array<string, string> $headers Cabeçalhos assinados (host, x-amz-date e x-amz-content-sha256 incluídos).
     * @param string                $uri     Caminho já codificado (/bucket/pasta/arquivo.webp).
     * @param string                $query   Query string canônica ('' quando não há).
     */
    public function authorization(string $method, string $uri, string $query, array $headers, string $payloadHash, int $time): string
    {
        return aws_signature::authorization($this->key, $this->secret, $this->region, 's3', $method, $uri, $query, $headers, $payloadHash, $time);
    }

    /**
     * Monta, assina e envia a requisição.
     *
     * @param array<string, string> $headers
     * @param resource|null         $sink    Grava o corpo da resposta aqui em vez de devolver.
     * @return array{0: int, 1: string} Status HTTP e corpo da resposta ('' com $sink).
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
        curl_close($curl);

        if ($response === false) {
            throw new \RuntimeException("Falha de conexão com o S3: {$error}");
        }

        return [$status, $sink !== null ? '' : (string) $response];
    }

    /**
     * Base da URL, host assinado e caminho codificado do objeto.
     *
     * @return array{0: string, 1: string, 2: string}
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
     * Mensagem de erro do XML do S3 (<Message>...</Message>).
     */
    private static function error_message(string $response): string
    {
        if (preg_match('~<Message>(.*?)</Message>~s', $response, $match)) {
            return $match[1];
        }

        return mb_substr(trim($response), 0, 200);
    }
}
