<?php

/**
 * App mínimo para download_server_test (router do php -S): faz o que o kernel faz
 * (buffer de saída aberto, link temporário antes do roteador, middleware na rota) e
 * responde com os objetos do item 12.
 *
 * Variáveis de ambiente: MUCRM_FRAMEWORK, APP_ROOT e FAKE_S3_PORT.
 */

$framework = (string) getenv('MUCRM_FRAMEWORK');
$root      = (string) getenv('APP_ROOT');

require $framework . '/vendor/autoload.php';

// No php -S com router, SCRIPT_NAME vem com o caminho pedido; no site é o public/index.php.
$_SERVER['SCRIPT_NAME'] = '/index.php';

(new ReflectionProperty(\MUCRM\engine\core\kernel::class, 'base_path'))->setValue(null, $root);
require_once $framework . '/engine/core/helpers.php';

use MUCRM\engine\core\config;
use MUCRM\engine\eloquent\builder;
use MUCRM\engine\eloquent\container;
use MUCRM\engine\foundation\temporary_files;
use MUCRM\engine\http\middleware\signed;
use MUCRM\engine\support\storage;

config::set('system.app_key', 'chave-do-servidor-de-teste-0123456789');
config::set('storage.disks.private', ['driver' => 'local', 'root' => $root . '/storage/app/private']);
config::set('storage.disks.s3', [
    'driver'   => 's3',
    'key'      => 'AKIATESTE',
    'secret'   => 'segredo-do-s3',
    'region'   => 'sa-east-1',
    'bucket'   => 'notas',
    'endpoint' => 'http://127.0.0.1:' . getenv('FAKE_S3_PORT'),
]);

// O kernel abre um buffer sem limite antes de tudo.
ob_start();

/** SQLite em arquivo que se apresenta como MySQL (a gramática do builder). */
final class report_pdo extends PDO
{
    public function getAttribute(int $attribute): mixed
    {
        return $attribute === PDO::ATTR_DRIVER_NAME ? 'mysql' : parent::getAttribute($attribute);
    }
}

$path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

if (temporary_files::intercept()) {
    exit;
}

switch (true) {
    case $path === '/backup.bin':
        res()->download($root . '/files/backup.bin', 'backup-março.bin')->send();
        break;

    case $path === '/baseline':
        echo 'ok';
        file_put_contents($root . '/peak-baseline.txt', (string) memory_get_peak_usage());
        break;

    case $path === '/report.csv':
        $pdo = new report_pdo('sqlite:' . $root . '/report.sqlite');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        container::set('db', $pdo);

        res()->csv((new builder($pdo, 'invoices'))->lazy_by_id(2000), 'faturas-2026.csv', [
            'number'   => 'Número',
            'customer' => 'Cliente',
            'total'    => 'Total',
        ], ['delimiter' => ';', 'bom' => true])->send();

        file_put_contents($root . '/peak-report.txt', (string) memory_get_peak_usage());
        break;

    case $path === '/s3-download':
        storage::download('relatorios/anual.bin', 'Relatório anual.bin', 's3')->send();
        file_put_contents($root . '/peak-s3.txt', (string) memory_get_peak_usage());
        break;

    case preg_match('~^/pedidos/(\d+)/aprovar$~', $path, $match) === 1:
        if (!(new signed())->handle()) {
            break;
        }

        echo 'Pedido ' . $match[1] . ' aprovado.';
        break;

    default:
        http_response_code(404);
        echo 'não encontrado';
}

// Como o kernel: o que sobrou no buffer sai no fim.
while (ob_get_level() > 0) {
    ob_end_flush();
}
