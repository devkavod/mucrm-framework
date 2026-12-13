<?php

namespace MUCRM\engine\support;

use MUCRM\engine\core\kernel;
use MUCRM\engine\foundation\temporary_files;
use MUCRM\engine\http\file_response;
use MUCRM\engine\http\responsable;
use MUCRM\engine\http\streamed_response;

/**
 * Onde os arquivos enviados ficam guardados: uma pasta do site (padrão) ou um bucket S3.
 *
 *   $path = storage::put('products/mesa.webp', $bytes);   // 'products/mesa.webp'
 *   storage::url($path);                                  // https://site.com.br/uploads/products/mesa.webp
 *   storage::delete($path);
 *
 * Sem configuração, os arquivos vão para public/uploads e são servidos direto pelo
 * servidor web: funciona em hospedagem compartilhada, sem symlink.
 *
 * Para usar S3 (AWS, Cloudflare R2, DigitalOcean Spaces, MinIO...), crie config/storage.php:
 *
 *   return [
 *       'default' => 's3',
 *       'disks'   => [
 *           's3' => [
 *               'driver'   => 's3',
 *               'key'      => '...',
 *               'secret'   => '...',
 *               'region'   => 'us-east-1',
 *               'bucket'   => 'minha-loja',
 *               'endpoint' => null,   // R2/Spaces/MinIO: a URL do serviço
 *               'url'      => null,   // URL pública/CDN dos arquivos (opcional)
 *           ],
 *       ],
 *   ];
 *
 * Guarde no banco o caminho devolvido por put() ('products/mesa.webp'), não a URL:
 * trocar de disco depois não exige mudar os registros.
 */
final class storage
{
    /** Disco padrão quando não há config/storage.php. */
    private const DEFAULT_DISKS = [
        'public' => [
            'driver' => 'local',
            'root'   => 'public/uploads',
            'url'    => '/uploads',
        ],
    ];

    /** @var array<string, s3_client> Clientes S3 já criados, por disco. */
    private static array $clients = [];

    /**
     * Grava o conteúdo no caminho do disco e devolve o caminho.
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
     * Copia um arquivo do disco local do servidor para o storage.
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
     * Conteúdo do arquivo, ou null se não existir.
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
     * O arquivo como stream (resource), sem carregar na memória; null se não existir.
     * Feche com fclose() depois de usar.
     *
     *   $stream = storage::read_stream('contratos/2026/0042.pdf', 'private');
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
     * Resposta de download do arquivo do storage. Devolva com return no handler.
     *
     *   return storage::download($invoice->pdf_path, "fatura-{$invoice->number}.pdf", 'private');
     *
     * Disco local: lido em blocos, com Range. S3: baixado para um temporário (memória
     * constante) e repassado; para arquivos grandes prefira redirecionar para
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
     * Link que abre o arquivo por um tempo, sem login: no S3, URL pré-assinada (até 7
     * dias); no disco local, URL assinada com a app_key servida pelo próprio site.
     * Depois do prazo, 403.
     *
     *   storage::temporary_url('notas/0042.pdf', 10, 'private');                          // abre no navegador
     *   storage::temporary_url('notas/0042.pdf', 10, 'private', ['download' => 'nota.pdf']); // baixa com esse nome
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
     * Caminho absoluto do arquivo num disco local, ou null se o disco é S3 ou o arquivo
     * não existe. O caminho passa pela mesma limpeza do put() ('..' é recusado).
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
     * O arquivo existe?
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
     * Apaga o arquivo. Aceita null/'' (nada a apagar) para facilitar:
     * storage::delete($product->image).
     *
     * @return bool true se apagou.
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
     * URL pública do arquivo. null/'' devolve ''.
     */
    public static function url(?string $path, ?string $disk = null): string
    {
        if ($path === null || trim($path) === '') {
            return '';
        }

        // Já é uma URL completa (ex.: imagem externa salva no banco).
        if (preg_match('~^https?://~i', $path)) {
            return $path;
        }

        $path   = self::clean($path);
        $config = self::disk($disk);

        if ($config['driver'] === 's3' && (string) ($config['url'] ?? '') === '') {
            return self::s3($disk, $config)->url($path);
        }

        $base = self::base_url($disk);

        // Disco local sem 'url' (ex.: arquivos privados em storage/app) não é público.
        if ($base === '') {
            throw new \LogicException('O disco [' . ($disk ?? self::default_disk()) . "] não tem URL pública ('url' em config/storage.php).");
        }

        return $base . '/' . self::encode_path($path);
    }

    /**
     * Endereço público da raiz do disco, sem barra no fim: 'https://loja.com/uploads',
     * 'https://img.loja.com' (R2/CDN) ou o endereço do bucket. '' quando o disco não é
     * público (ex.: private). É o que o storage_url() do JavaScript usa.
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

        // URL relativa ('/uploads') fica com o endereço do site na frente.
        if (!preg_match('~^https?://~i', $url)) {
            $url = rtrim(url_manager::get_base_url(), '/') . '/' . ltrim($url, '/');
        }

        return rtrim($url, '/');
    }

    /**
     * Configuração do disco: config/storage.php por cima dos padrões do framework.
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
     * Nome de disco padrão (config storage.default ou 'public').
     */
    public static function default_disk(): string
    {
        return (string) (config('storage.default') ?: 'public');
    }

    /**
     * Esquece os clientes S3 criados (útil em testes ao trocar a configuração).
     */
    public static function flush(): void
    {
        self::$clients = [];
    }

    /**
     * Caminho relativo seguro: barras normais, sem '..', sem começar em '/' ou em letra de drive.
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
     * Caminho absoluto do arquivo no disco local (root relativo à raiz do projeto).
     */
    private static function local_path(array $config, string $path): string
    {
        $root = str_replace('\\', '/', (string) ($config['root'] ?? 'public/uploads'));

        // root relativo ('public/uploads') parte da raiz do projeto.
        if (!preg_match('~^([a-zA-Z]:)?/~', $root)) {
            $root = kernel::base_path($root);
        }

        return rtrim($root, '/') . '/' . $path;
    }

    /**
     * Codifica cada pedaço do caminho para a URL (espaços, acentos), mantendo as barras.
     */
    private static function encode_path(string $path): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $path)));
    }

    /**
     * Content-Type pelo nome do arquivo (para o S3 entregar com o tipo certo).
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
