<?php

namespace MUCRM\engine\support;

use MUCRM\engine\core\kernel;
use MUCRM\engine\foundation\temporary_files;
use MUCRM\engine\http\file_response;
use MUCRM\engine\http\responsable;
use MUCRM\engine\http\streamed_response;

/**
 * Where uploaded files are stored: a folder on the site (the default) or an S3 bucket.
 *
 *   $path = storage::put('products/table.webp', $bytes);   // 'products/table.webp'
 *   storage::url($path);                                  // https://site.example/uploads/products/table.webp
 *   storage::delete($path);
 *
 * With no configuration, files go to public/uploads and are served directly by the
 * web server: it works on shared hosting, with no symlink.
 *
 * To use S3 (AWS, Cloudflare R2, DigitalOcean Spaces, MinIO, ...), create config/storage.php:
 *
 *   return [
 *       'default' => 's3',
 *       'disks'   => [
 *           's3' => [
 *               'driver'   => 's3',
 *               'key'      => '...',
 *               'secret'   => '...',
 *               'region'   => 'us-east-1',
 *               'bucket'   => 'my-store',
 *               'endpoint' => null,   // R2/Spaces/MinIO: the service URL
 *               'url'      => null,   // public/CDN URL of the files (optional)
 *           ],
 *       ],
 *   ];
 *
 * Store in the database the path put() returns ('products/table.webp'), not the URL:
 * switching disks later does not require changing the records.
 */
final class storage
{
    /** Default disk when there is no config/storage.php. */
    private const DEFAULT_DISKS = [
        'public' => [
            'driver' => 'local',
            'root'   => 'public/uploads',
            'url'    => '/uploads',
        ],
    ];

    /** @var array<string, s3_client> S3 clients already created, by disk. */
    private static array $clients = [];

    /**
     * Writes the contents at the path on the disk and returns the path.
     */
    public static function put(string $path, string $contents, ?string $disk = null): string
    {
        $path   = self::clean($path);
        $config = self::disk($disk);

        if ($config['driver'] === 's3') {
            self::s3($disk, $config)->put($path, $contents, self::mime_for($path));

            return $path;
        }

        $file = self::local_path($config, $path);

        if (!is_dir(dirname($file)) && !mkdir(dirname($file), 0775, true) && !is_dir(dirname($file))) {
            throw new \RuntimeException("Não foi possível criar a pasta de {$path}.");
        }

        if (file_put_contents($file, $contents) === false) {
            throw new \RuntimeException("Não foi possível gravar {$path}.");
        }

        return $path;
    }

    /**
     * Copies a file from the server's local disk into storage.
     */
    public static function put_file(string $path, string $source, ?string $disk = null): string
    {
        $contents = file_get_contents($source);

        if ($contents === false) {
            throw new \RuntimeException("Não foi possível ler {$source}.");
        }

        return self::put($path, $contents, $disk);
    }

    /**
     * File contents, or null when it does not exist.
     */
    public static function get(string $path, ?string $disk = null): ?string
    {
        $path   = self::clean($path);
        $config = self::disk($disk);

        if ($config['driver'] === 's3') {
            return self::s3($disk, $config)->get($path);
        }

        $file = self::local_path($config, $path);

        return is_file($file) ? (string) file_get_contents($file) : null;
    }

    /**
     * The file as a stream (resource), without loading it into memory; null when it does not exist.
     * Close it with fclose() after use.
     *
     *   $stream = storage::read_stream('contracts/2026/0042.pdf', 'private');
     *
     * @return resource|null
     */
    public static function read_stream(string $path, ?string $disk = null)
    {
        $path   = self::clean($path);
        $config = self::disk($disk);

        if ($config['driver'] === 's3') {
            return self::s3($disk, $config)->read_stream($path);
        }

        $file = self::local_path($config, $path);

        if (!is_file($file)) {
            return null;
        }

        $stream = fopen($file, 'rb');

        return $stream === false ? null : $stream;
    }

    /**
     * Download response for a file in storage. Return it from the handler.
     *
     *   return storage::download($invoice->pdf_path, "invoice-{$invoice->number}.pdf", 'private');
     *
     * Local disk: read in chunks, with Range. S3: downloaded to a temp file (constant
     * memory) and passed through; for large files, prefer redirecting to
     * temporary_url().
     */
    public static function download(string $path, ?string $name = null, ?string $disk = null, string $disposition = 'attachment'): responsable
    {
        $path   = self::clean($path);
        $config = self::disk($disk);
        $name   = $name !== null && $name !== '' ? $name : basename($path);

        if ($config['driver'] !== 's3') {
            $file = self::local_path($config, $path);

            if (!is_file($file)) {
                throw new \RuntimeException("Arquivo não encontrado no storage: [{$path}].");
            }

            return new file_response($file, $name, [], $disposition);
        }

        $stream = self::s3($disk, $config)->read_stream($path);

        if ($stream === null) {
            throw new \RuntimeException("Arquivo não encontrado no storage: [{$path}].");
        }

        $size = (int) (fstat($stream)['size'] ?? 0);

        return new streamed_response(static function () use ($stream): void {
            while (!feof($stream)) {
                echo fread($stream, 65536);
                streamed_response::flush_output();
            }

            fclose($stream);
        }, null, [
            'Content-Type'           => file_response::mime_for($name),
            'Content-Disposition'    => file_response::disposition($disposition, $name),
            'Content-Length'         => (string) $size,
            'Cache-Control'          => 'private, max-age=0, must-revalidate',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Link that opens the file for a while, with no login: on S3, a presigned URL (up to 7
     * days); on the local disk, a URL signed with the app_key and served by the site itself.
     * After it expires, 403.
     *
     *   storage::temporary_url('invoices/0042.pdf', 10, 'private');                          // opens in the browser
     *   storage::temporary_url('invoices/0042.pdf', 10, 'private', ['download' => 'invoice.pdf']); // downloads with that name
     *
     * @param array{download?: string} $options
     */
    public static function temporary_url(string $path, int $minutes, ?string $disk = null, array $options = []): string
    {
        if ($minutes < 1) {
            throw new \InvalidArgumentException('O link temporário precisa valer pelo menos 1 minuto.');
        }

        $path     = self::clean($path);
        $name     = ($disk ?? self::default_disk());
        $config   = self::disk($disk);
        $download = isset($options['download']) ? (string) $options['download'] : '';

        if ($config['driver'] === 's3') {
            $params = $download !== ''
                ? ['response-content-disposition' => file_response::disposition('attachment', $download)]
                : [];

            return self::s3($disk, $config)->temporary_url($path, $minutes * 60, $params);
        }

        $url = rtrim(url_manager::get_base_url(), '/') . temporary_files::PATH . '/' . rawurlencode($name) . '/' . self::encode_path($path);

        if ($download !== '') {
            $url .= '?download=' . rawurlencode($download);
        }

        return url_signer::sign($url, $minutes);
    }

    /**
     * Absolute path of a file on a local disk, or null when the disk is S3 or the file
     * does not exist. The path goes through the same cleanup as put() ('..' is refused).
     */
    public static function local_file(string $path, ?string $disk = null): ?string
    {
        $path   = self::clean($path);
        $config = self::disk($disk);

        if ($config['driver'] === 's3') {
            return null;
        }

        $file = self::local_path($config, $path);

        return is_file($file) ? $file : null;
    }

    /**
     * Does the file exist?
     */
    public static function exists(string $path, ?string $disk = null): bool
    {
        $path   = self::clean($path);
        $config = self::disk($disk);

        if ($config['driver'] === 's3') {
            return self::s3($disk, $config)->exists($path);
        }

        return is_file(self::local_path($config, $path));
    }

    /**
     * Deletes the file. Accepts null/'' (nothing to delete) so this is easy:
     * storage::delete($product->image).
     *
     * @return bool true when it deleted the file.
     */
    public static function delete(?string $path, ?string $disk = null): bool
    {
        if ($path === null || trim($path) === '') {
            return false;
        }

        $path   = self::clean($path);
        $config = self::disk($disk);

        if ($config['driver'] === 's3') {
            return self::s3($disk, $config)->delete($path);
        }

        $file = self::local_path($config, $path);

        return is_file($file) && @unlink($file);
    }

    /**
     * Public URL of the file. null/'' returns ''.
     */
    public static function url(?string $path, ?string $disk = null): string
    {
        if ($path === null || trim($path) === '') {
            return '';
        }

        // Already a full URL (for example an external image saved in the database).
        if (preg_match('~^https?://~i', $path)) {
            return $path;
        }

        $path   = self::clean($path);
        $config = self::disk($disk);

        if ($config['driver'] === 's3' && (string) ($config['url'] ?? '') === '') {
            return self::s3($disk, $config)->url($path);
        }

        $base = self::base_url($disk);

        // A local disk with no 'url' (for example private files in storage/app) is not public.
        if ($base === '') {
            throw new \LogicException('O disco [' . ($disk ?? self::default_disk()) . "] não tem URL pública ('url' em config/storage.php).");
        }

        return $base . '/' . self::encode_path($path);
    }

    /**
     * Public address of the disk root, with no trailing slash: 'https://shop.example/uploads',
     * 'https://img.shop.example' (R2/CDN), or the bucket address. '' when the disk is not
     * public (for example private). This is what JavaScript's storage_url() uses.
     */
    public static function base_url(?string $disk = null): string
    {
        $config = self::disk($disk);
        $url    = (string) ($config['url'] ?? '');

        if ($config['driver'] === 's3' && $url === '') {
            return rtrim(self::s3($disk, $config)->url(''), '/');
        }

        if ($url === '') {
            return '';
        }

        // A relative URL ('/uploads') gets the site address in front.
        if (!preg_match('~^https?://~i', $url)) {
            $url = rtrim(url_manager::get_base_url(), '/') . '/' . ltrim($url, '/');
        }

        return rtrim($url, '/');
    }

    /**
     * Disk configuration: config/storage.php on top of the framework defaults.
     *
     * @return array<string, mixed>
     */
    public static function disk(?string $name = null): array
    {
        $name ??= (string) (config('storage.default') ?: 'public');

        $configured = config("storage.disks.{$name}");
        $config     = is_array($configured)
            ? array_merge(self::DEFAULT_DISKS[$name] ?? [], $configured)
            : (self::DEFAULT_DISKS[$name] ?? null);

        if ($config === null) {
            throw new \InvalidArgumentException("Disco de storage não configurado: [{$name}]. Defina em config/storage.php.");
        }

        $config['driver'] = (string) ($config['driver'] ?? 'local');

        if (!in_array($config['driver'], ['local', 's3'], true)) {
            throw new \InvalidArgumentException("Driver de storage desconhecido: [{$config['driver']}]. Use local ou s3.");
        }

        return $config;
    }

    /**
     * Default disk name (config storage.default, or 'public').
     */
    public static function default_disk(): string
    {
        return (string) (config('storage.default') ?: 'public');
    }

    /**
     * Forgets the S3 clients that were created (useful in tests when the configuration changes).
     */
    public static function flush(): void
    {
        self::$clients = [];
    }

    /**
     * Safe relative path: normal slashes, no '..', and it does not start with '/' or a drive letter.
     */
    private static function clean(string $path): string
    {
        $path = trim(str_replace('\\', '/', $path), '/');

        if ($path === '' || preg_match('~(^|/)\.\.?(/|$)~', $path) || preg_match('~^[a-zA-Z]:~', $path) || str_contains($path, "\0")) {
            throw new \InvalidArgumentException("Caminho de storage inválido: [{$path}].");
        }

        return preg_replace('~/+~', '/', $path);
    }

    /**
     * Absolute path of the file on the local disk (root relative to the project root).
     */
    private static function local_path(array $config, string $path): string
    {
        $root = str_replace('\\', '/', (string) ($config['root'] ?? 'public/uploads'));

        // A relative root ('public/uploads') starts from the project root.
        if (!preg_match('~^([a-zA-Z]:)?/~', $root)) {
            $root = kernel::base_path($root);
        }

        return rtrim($root, '/') . '/' . $path;
    }

    /**
     * Encodes each path segment for the URL (spaces, accents), keeping the slashes.
     */
    private static function encode_path(string $path): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $path)));
    }

    /**
     * Content-Type from the file name (so S3 serves it with the right type).
     */
    private static function mime_for(string $path): string
    {
        return uploaded_file::MIME_BY_EXTENSION[strtolower(pathinfo($path, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
    }

    private static function s3(?string $disk, array $config): s3_client
    {
        $key = $disk ?? self::default_disk();

        return self::$clients[$key] ??= new s3_client($config);
    }
}
