<?php

/**
 * Onde os uploads são gravados. O disco padrão e as chaves do S3 vêm do .env.
 *
 * Use com $file->put('products'), image(...)->put('products'), storage::put(...) e
 * storage_url('products/foto.webp'). O terceiro argumento de put() escolhe outro disco:
 * $file->put('notas', null, 'private').
 *
 * Documentação: https://mucrm.com.br/docs/core/file-upload
 */

return [
    // Disco usado quando nenhum é informado: public, private ou s3.
    'default' => env('FILESYSTEM_DISK', 'public'),

    'disks' => [
        // Pasta dentro de public/: o servidor web entrega os arquivos sem symlink nem comando.
        // 'root' relativo parte da raiz do projeto; 'url' relativa ganha o endereço do site.
        'public' => [
            'driver' => 'local',
            'root'   => 'public/uploads',
            'url'    => '/uploads',
        ],

        // Arquivos privados (notas fiscais, backups): fora de public/ e sem URL.
        'private' => [
            'driver' => 'local',
            'root'   => 'storage/app',
        ],

        // S3, Cloudflare R2, DigitalOcean Spaces, MinIO. Sem SDK: o framework assina as
        // requisições sozinho (precisa da extensão curl). Para usar como padrão:
        // FILESYSTEM_DISK=s3 no .env.
        's3' => [
            'driver'   => 's3',
            'key'      => env('AWS_ACCESS_KEY_ID', ''),
            'secret'   => env('AWS_SECRET_ACCESS_KEY', ''),
            'region'   => env('AWS_DEFAULT_REGION', 'us-east-1'),
            'bucket'   => env('AWS_BUCKET', ''),
            'endpoint' => env('AWS_ENDPOINT'),   // R2, Spaces, MinIO: a URL do serviço. Vazio = AWS.
            'url'      => env('AWS_URL'),        // domínio público ou CDN dos arquivos. Vazio = URL do bucket.
            'acl'      => env('AWS_ACL'),        // public-read quando o bucket usa ACL.
        ],
    ],
];
