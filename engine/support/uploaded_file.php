<?php

namespace MUCRM\engine\support;

/**
 * Class uploaded_file
 *
 * Handles file uploads, providing methods to access file properties,
 * validate sizes and MIME types, and store files locally or convert them.
 *
 * @package App\mucrm\engine\support
 */
class uploaded_file
{
    /**
     * The uploaded file details array (usually from $_FILES).
     *
     * @var array<string, mixed>
     */
    protected array $file;

    /**
     * uploaded_file constructor.
     *
     * @param array<string, mixed> $file The uploaded file array structure.
     */
    public function __construct(array $file)
    {
        $this->file = $file;
    }

    /**
     * Verifica se o arquivo existe globalmente na requisição.
     *
     * @param string $key The key name in the $_FILES array.
     * @return bool True if the file exists and has no errors, false otherwise.
     */
    public static function has(string $key): bool
    {
        return isset($_FILES[$key]) &&
            $_FILES[$key]['error'] !== UPLOAD_ERR_NO_FILE &&
            $_FILES[$key]['error'] === UPLOAD_ERR_OK;
    }

    /**
     * Fábrica estática para capturar o arquivo.
     *
     * @param string $key The key name in the $_FILES array.
     * @return self|null Returns an instance of uploaded_file or null if not found/invalid.
     */
    public static function resolve(string $key): ?self
    {
        if (!self::has($key)) {
            return null;
        }

        return new self($_FILES[$key]);
    }

    /**
     * Retrieves the original client-side file name.
     *
     * @return string The original file name.
     */
    public function get_client_original_name(): string
    {
        return $this->file['name'] ?? '';
    }

    /**
     * Retrieves the original client-side file extension.
     *
     * @return string The original file extension in lowercase.
     */
    public function get_client_original_extension(): string
    {
        return mb_strtolower(pathinfo($this->get_client_original_name(), PATHINFO_EXTENSION));
    }

    /**
     * Obtém o tipo MIME original do arquivo
     *
     * @return string The file's MIME type.
     */
    public function get_mime_type_original(): string
    {
        $finfo = new \finfo(FILEINFO_MIME_TYPE);

        return $finfo->file($this->file['tmp_name']);
    }

    /**
     * Retrieves the real path to the temporarily uploaded file.
     *
     * @return string The real path to the file, or an empty string if invalid.
     */
    public function get_real_path(): string
    {
        $path = $this->file['tmp_name'] ?? '';

        // Verifica se o caminho existe e se é um arquivo válido
        if ($path && is_uploaded_file($path)) {
            return $path;
        }

        return '';
    }

    /**
     * Converte e salva a imagem como WebP
     *
     * @param string $path The relative path to save the file.
     * @param string $fileName The name of the file to be saved.
     * @param int $width The target width for the converted image.
     * @param int $height The target height for the converted image.
     * @param int $quality The WebP compression quality (0-100).
     * @return bool True if the image was successfully converted and saved, false otherwise.
     */
    public function store_as_webp(string $path, string $fileName, int $width = 300, int $height = 300, int $quality = 80): bool
    {
        $source = $this->file['tmp_name'];

        if (!$source || !is_uploaded_file($source)) {
            return false;
        }

        if (!$this->is_valid_mime() || !$this->is_valid_size(5)) {
            return false;
        }

        $fileName = basename($fileName);

        try {
            $destinationPath = safe_public_path(str_replace('.', '/', $path), true, true);
            $fullPath        = $destinationPath . DIRECTORY_SEPARATOR . $fileName;
        } catch (\InvalidArgumentException $e) {
            return false;
        }

        $info = \getimagesize($source);

        if (!$info) {
            return false;
        }

        $image = match ($info['mime']) {
            'image/jpeg' => \imagecreatefromjpeg($source),
            'image/png'  => \imagecreatefrompng($source),
            'image/jpg'  => \imagecreatefromjpeg($source),
            'image/gif'  => \imagecreatefromgif($source),
            'image/webp' => function_exists('imagecreatefromwebp') ? \imagecreatefromwebp($source) : null,
            default      => null
        };

        if (!$image) {
            return false;
        }

        $canvas = \imagecreatetruecolor($width, $height);
        \imagealphablending($canvas, false);
        \imagesavealpha($canvas, true);

        $transparent = \imagecolorallocatealpha($canvas, 255, 255, 255, 127);
        \imagefill($canvas, 0, 0, $transparent);

        \imagecopyresampled($canvas, $image, 0, 0, 0, 0, $width, $height, $info[0], $info[1]);

        $success = \imagewebp($canvas, $fullPath, $quality);

        \imagedestroy($image);
        \imagedestroy($canvas);

        return $success;
    }

    /**
     * Apenas move o arquivo original
     *
     * @param string $path The relative path where the file should be stored.
     * @param string $fileName The name of the file to save.
     * @return bool True on success, false on failure.
     * @throws \Exception If the file extension is considered dangerous.
     */
    public function store(string $path, string $fileName, array $allowedExts = ['jpg', 'jpeg', 'png', 'gif', 'webp'], ?array $allowedMimes = null): bool
    {
        $fileName = basename($fileName);

        $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));

        if (!in_array($ext, $allowedExts, true)) {
            throw new \Exception("Tipo de arquivo não permitido.");
        }

        if ($allowedMimes === null) {
            $allowedMimes = ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/jpg'];

            if (in_array('pdf', $allowedExts, true)) {
                $allowedMimes[] = 'application/pdf';
            }
        }

        if (!$this->is_valid_mime($allowedMimes) || !$this->is_valid_size(5)) {
            throw new \Exception("Arquivo inválido (MIME/tamanho).");
        }

        $destinationPath = safe_public_path($path, true, true);

        return move_uploaded_file(
            $this->file['tmp_name'],
            $destinationPath . DIRECTORY_SEPARATOR . $fileName
        );
    }

    /**
     * Validates if the uploaded file size is within the allowed limit.
     *
     * @param int $maxMb The maximum allowed size in Megabytes.
     * @return bool True if the file size is valid, false otherwise.
     */
    public function is_valid_size(int $maxMb = 2): bool
    {
        return $this->file['size'] <= ($maxMb * 1024 * 1024);
    }

    /**
     * Validates if the uploaded file's MIME type is within the allowed list.
     *
     * @param array<int, string> $allowed An array of allowed MIME types.
     * @return bool True if the MIME type is allowed, false otherwise.
     */
    public function is_valid_mime(array $allowed = ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/jpg']): bool
    {
        // Usar finfo que lê os bytes reais do arquivo
        $finfo    = new \finfo(FILEINFO_MIME_TYPE);
        $realMime = $finfo->file($this->file['tmp_name']);

        return in_array($realMime, $allowed, true);
    }

    /**
     * Remove um arquivo do diretório public.
     *
     * @param string|null $path Caminho relativo (ex: 'platform/avatar/foto.webp')
     * @return bool True if the file was successfully deleted, false otherwise.
     */
    public static function delete(?string $path): bool
    {
        if (!$path) {
            return false;
        }

        try {
            $fullPath = safe_public_path($path, false, false);
        } catch (\InvalidArgumentException $e) {
            return false;
        }

        if (file_exists($fullPath) && is_file($fullPath)) {
            return @unlink($fullPath);
        }

        return false;
    }

    /**
     * Converte e salva a imagem enviada no formato BMP (16x12) para marcas de guilda do WYD.
     *
     * @param string $path Caminho relativo público (ex: 'guilds')
     * @param int $guildId ID da guilda (Index)
     * @param int $serverGroup Grupo do servidor (padrão: 3)
     * @param array<int> $channels Lista de canais para gerar o arquivo (padrão: [0, 1, 2])
     * @return bool True se a conversão e geração de todos os arquivos foi bem-sucedida.
     */
    public function store_as_guild_mark_bmp(string $path, int $guildId, int $serverGroup = 3, array $channels = [0, 1, 2]): bool
    {
        $source = $this->file['tmp_name'] ?? '';

        if (!$source || !is_uploaded_file($source)) {
            return false;
        }

        if (!$this->is_valid_mime() || !$this->is_valid_size(2)) {
            return false;
        }

        try {
            $destinationPath = safe_public_path($path, true, true);
        } catch (\InvalidArgumentException $e) {
            return false;
        }

        $info = \getimagesize($source);

        if (!$info) {
            return false;
        }

        // Carrega a imagem de origem conforme o MIME tipo enviado
        $image = match ($info['mime']) {
            'image/jpeg', 'image/jpg' => \imagecreatefromjpeg($source),
            'image/png'  => \imagecreatefrompng($source),
            'image/gif'  => \imagecreatefromgif($source),
            'image/webp' => function_exists('imagecreatefromwebp') ? \imagecreatefromwebp($source) : null,
            'image/bmp'  => function_exists('imagecreatefrombmp') ? \imagecreatefrombmp($source) : null,
            default      => null
        };

        if (!$image) {
            return false;
        }

        // Redimensiona/corta para o padrão estrito de 16x12 pixels do cliente WYD
        $width  = 16;
        $height = 12;
        $canvas = \imagecreatetruecolor($width, $height);

        \imagecopyresampled($canvas, $image, 0, 0, 0, 0, $width, $height, $info[0], $info[1]);

        $serverFormatted = str_pad((string) $serverGroup, 2, '0', STR_PAD_LEFT);
        $guildFormatted  = str_pad((string) $guildId, 4, '0', STR_PAD_LEFT);
        $allSaved        = true;

        // Gera os arquivos para cada canal no formato nativo esperado pelo cliente (ex: b03000012.bmp)
        foreach ($channels as $channel) {
            $channelFormatted = str_pad((string) $channel, 2, '0', STR_PAD_LEFT);
            $fileName         = "b{$serverFormatted}{$channelFormatted}{$guildFormatted}.bmp";
            $fullPath         = $destinationPath . DIRECTORY_SEPARATOR . $fileName;

            if (!\imagebmp($canvas, $fullPath)) {
                $allSaved = false;
            }
        }

        \imagedestroy($image);
        \imagedestroy($canvas);

        return $allSaved;
    }
}
