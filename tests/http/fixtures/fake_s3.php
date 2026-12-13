<?php

/**
 * S3 de mentira para os testes (router do php -S). Confere a assinatura AWS V4 de cada
 * requisição como o S3 faz: pelo cabeçalho Authorization (PUT/GET/HEAD/DELETE do
 * s3_client) ou pela query (link pré-assinado, que também vence pelo X-Amz-Expires).
 *
 * Variáveis de ambiente: FAKE_S3_ROOT (pasta dos objetos), FAKE_S3_KEY, FAKE_S3_SECRET e
 * MUCRM_FRAMEWORK (raiz do framework, para usar o mesmo aws_signature).
 */

require getenv('MUCRM_FRAMEWORK') . '/vendor/autoload.php';

use MUCRM\engine\support\aws_signature;

$root   = (string) getenv('FAKE_S3_ROOT');
$key    = (string) getenv('FAKE_S3_KEY');
$secret = (string) getenv('FAKE_S3_SECRET');

$method = $_SERVER['REQUEST_METHOD'];
$uri    = explode('?', $_SERVER['REQUEST_URI'], 2)[0];
$host   = $_SERVER['HTTP_HOST'];

parse_str((string) ($_SERVER['QUERY_STRING'] ?? ''), $query);

function fail(int $status, string $code, string $message): never
{
    http_response_code($status);
    header('Content-Type: application/xml');
    echo "<?xml version=\"1.0\"?><Error><Code>{$code}</Code><Message>{$message}</Message></Error>";
    exit;
}

function amz_time(string $date): int
{
    $parsed = DateTimeImmutable::createFromFormat('Ymd\THis\Z', $date, new DateTimeZone('UTC'));

    return $parsed ? $parsed->getTimestamp() : 0;
}

if (isset($query['X-Amz-Signature'])) {
    // Link pré-assinado: só GET.
    $time    = amz_time((string) ($query['X-Amz-Date'] ?? ''));
    $expires = (int) ($query['X-Amz-Expires'] ?? 0);
    $scope   = explode('/', (string) ($query['X-Amz-Credential'] ?? ''));

    if (($scope[0] ?? '') !== $key) {
        fail(403, 'InvalidAccessKeyId', 'Chave desconhecida.');
    }

    $extra = array_filter($query, static fn ($name) => !str_starts_with((string) $name, 'X-Amz-'), ARRAY_FILTER_USE_KEY);

    $expected = aws_signature::presigned_query($key, $secret, $scope[2] ?? '', 's3', $method, $host, $uri, $extra, max(1, $expires), $time);

    if (!hash_equals(substr($expected, strrpos($expected, '=') + 1), (string) $query['X-Amz-Signature'])) {
        fail(403, 'SignatureDoesNotMatch', 'Assinatura não confere.');
    }

    if (time() > $time + $expires) {
        fail(403, 'AccessDenied', 'Request has expired');
    }

    if (isset($query['response-content-disposition'])) {
        header('Content-Disposition: ' . $query['response-content-disposition']);
    }
} else {
    $authorization = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? '');

    if (!preg_match('~Credential=([^/]+)/\d{8}/([^/]+)/s3/aws4_request, SignedHeaders=([^,]+), Signature=([0-9a-f]{64})~', $authorization, $match)) {
        fail(403, 'AccessDenied', 'Sem assinatura.');
    }

    if ($match[1] !== $key) {
        fail(403, 'InvalidAccessKeyId', 'Chave desconhecida.');
    }

    $headers = [];

    foreach (explode(';', $match[3]) as $name) {
        $headers[$name] = $name === 'host'
            ? $host
            : (string) ($_SERVER['HTTP_' . strtoupper(str_replace('-', '_', $name))] ?? $_SERVER[strtoupper(str_replace('-', '_', $name))] ?? '');
    }

    $body        = $method === 'PUT' ? (string) file_get_contents('php://input') : '';
    $payloadHash = (string) ($_SERVER['HTTP_X_AMZ_CONTENT_SHA256'] ?? '');

    if ($payloadHash !== hash('sha256', $body)) {
        fail(400, 'XAmzContentSHA256Mismatch', 'Hash do corpo não confere.');
    }

    $expected = aws_signature::authorization($key, $secret, $match[2], 's3', $method, $uri, '', $headers, $payloadHash, amz_time((string) ($_SERVER['HTTP_X_AMZ_DATE'] ?? '')));

    if (!hash_equals($expected, $authorization)) {
        fail(403, 'SignatureDoesNotMatch', 'Assinatura não confere.');
    }
}

$file = $root . '/' . sha1(rawurldecode($uri));

switch ($method) {
    case 'PUT':
        file_put_contents($file, $body);
        file_put_contents($file . '.type', (string) ($_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? 'application/octet-stream'));
        http_response_code(200);
        break;

    case 'GET':
    case 'HEAD':
        if (!is_file($file)) {
            fail(404, 'NoSuchKey', 'Objeto não existe.');
        }

        header('Content-Type: ' . file_get_contents($file . '.type'));
        header('Content-Length: ' . filesize($file));

        if ($method === 'GET') {
            readfile($file);
        }
        break;

    case 'DELETE':
        @unlink($file);
        @unlink($file . '.type');
        http_response_code(204);
        break;

    default:
        fail(405, 'MethodNotAllowed', 'Método não aceito.');
}
