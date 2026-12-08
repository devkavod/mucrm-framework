<?php

/**
 * Onde os uploads são gravados. Criado pelo "php mucrm publish:storage". Sem este arquivo,
 * vale o disco 'public' abaixo: public/uploads, servido em /uploads.
 *
 * Use com $file->put('products'), image(...)->put('products'), storage::put(...) e
 * storage_url('products/foto.webp'). O terceiro argumento de put() escolhe outro disco.
 *
 * Documentação: https://mucrm.com.br/docs/core/file-upload
 */

return [
    // Disco usado quando nenhum é informado.
    'default' => 'public',

    'disks' => [
        // Pasta dentro de public/: o servidor web entrega os arquivos sem symlink nem comando.
        // 'root' relativo parte da raiz do projeto; 'url' relativa ganha o endereço do site.
        'public' => [
            'driver' => 'local',
            'root'   => 'public/uploads',
            'url'    => '/uploads',
        ],

        // Arquivos privados (notas fiscais, backups): fora de public/ e sem URL.
        // 'private' => [
        //     'driver' => 'local',
        //     'root'   => 'storage/app',
        // ],

        // S3, Cloudflare R2, DigitalOcean Spaces, MinIO. Sem SDK: o framework assina as
        // requisições sozinho (precisa da extensão curl). Para usar como padrão, troque o
        // 'default' acima por 's3'. Este arquivo guarda as chaves, como o config/system.php
        // guarda a senha do banco: cuidado ao publicar o projeto em repositório aberto.
        // 's3' => [
        //     'driver'   => 's3',
        //     'key'      => '',
        //     'secret'   => '',
        //     'region'   => 'us-east-1',
        //     'bucket'   => '',
        //     'endpoint' => null,   // R2, Spaces, MinIO: a URL do serviço. null = AWS.
        //     'url'      => null,   // domínio público ou CDN dos arquivos. null = URL do bucket.
        //     'acl'      => null,   // 'public-read' quando o bucket usa ACL.
        // ],
    ],
];
