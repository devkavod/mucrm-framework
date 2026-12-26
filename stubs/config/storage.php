<?php

/**
 * Where uploads are stored. The default disk and the S3 keys come from .env.
 *
 * Use with $file->put('products'), image(...)->put('products'), storage::put(...), and
 * storage_url('products/foto.webp'). The third argument of put() picks another disk:
 * $file->put('notas', null, 'private').
 *
 * Docs: https://mucrm.com.br/docs/core/file-upload
 */

return [
    // Disk used when none is given: public, private, or s3.
    'default' => env('FILESYSTEM_DISK', 'public'),

    'disks' => [
        // Folder inside public/: the web server delivers the files directly, with no extra command.
        // 'root' without a full path starts at the project root; the site address is added to 'url'.
        'public' => [
            'driver' => 'local',
            'root'   => 'public/uploads',
            'url'    => '/uploads',
        ],

        // Private files (invoices, backups): outside public/, with no URL.
        'private' => [
            'driver' => 'local',
            'root'   => 'storage/app',
        ],

        // S3, Cloudflare R2, DigitalOcean Spaces, MinIO. No extra package: the framework talks to
        // them directly (needs PHP's curl extension). To use it as the default disk:
        // FILESYSTEM_DISK=s3 in .env.
        's3' => [
            'driver'   => 's3',
            'key'      => env('AWS_ACCESS_KEY_ID', ''),
            'secret'   => env('AWS_SECRET_ACCESS_KEY', ''),
            'region'   => env('AWS_DEFAULT_REGION', 'us-east-1'),
            'bucket'   => env('AWS_BUCKET', ''),
            'endpoint' => env('AWS_ENDPOINT'),   // R2, Spaces, MinIO: the service URL. Empty = AWS.
            'url'      => env('AWS_URL'),        // Public domain or CDN for the files. Empty = the bucket URL.
            'acl'      => env('AWS_ACL'),        // public-read when the bucket uses ACLs.
        ],
    ],
];
