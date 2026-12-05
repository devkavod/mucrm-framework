<?php

namespace MUCRM\engine\support;

/**
 * Arquivo enviado por upload ($_FILES).
 *
 *   $file = uploaded_file::resolve('avatar');
 *
 *   if ($file && $file->store_as_webp('platform/avatar', $user->id . '.webp', 256, 256)) {
 *       // salvo em public/platform/avatar/
 *   }
 *
 * Os destinos são sempre relativos à pasta public e validados por safe_public_path()
 * (caminhos absolutos e '..' são recusados). O MIME é verificado pelo conteúdo real
 * do arquivo, não pelo informado pelo navegador.
 */
class uploaded_file
{
    /**
     * Entrada de $_FILES (name, type, tmp_name, error, size).
     *
     * @var array<string, mixed>
     */
    protected array $file;

    /**
     * @param array<string, mixed> $file Entrada de $_FILES. Prefira uploaded_file::resolve().
     */
    public function __construct(array $file)
    {
        $this->file = $file;
    }

    /**
     * Indica se a requisição trouxe o arquivo, enviado sem erro.
     *
     * @param string $key Nome do campo em $_FILES.
     */
    public static function has(string $key): bool
    {
        return isset($_FILES[$key]) &&
            $_FILES[$key]['error'] !== UPLOAD_ERR_NO_FILE &&
            $_FILES[$key]['error'] === UPLOAD_ERR_OK;
    }

    /**
     * Cria a instância a partir de $_FILES.
     *
     * @param string $key Nome do campo em $_FILES.
     * @return self|null null quando o arquivo não foi enviado ou chegou com erro.
     */
    public static function resolve(string $key): ?self
    {
        if (!self::has($key)) {
            return null;
        }

        return new self($_FILES[$key]);
    }

    /**
     * Nome original do arquivo, como veio do navegador (não confiável).
     */
    public function get_client_original_name(): string
    {
        return $this->file['name'] ?? '';
    }

    /**
     * Extensão do nome original, em minúsculas.
     */
    public function get_client_original_extension(): string
    {
        return mb_strtolower(pathinfo($this->get_client_original_name(), PATHINFO_EXTENSION));
    }

    /**
     * MIME real do arquivo, detectado pelo conteúdo (finfo).
     */
    public function get_mime_type_original(): string
    {
        $finfo = new \finfo(FILEINFO_MIME_TYPE);

        return $finfo->file($this->file['tmp_name']);
    }

    /**
     * Caminho do arquivo temporário do upload.
     *
     * @return string Caminho, ou '' se não for um upload válido.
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
     * Redimensiona a imagem e a salva em WebP (aceita JPEG, PNG, GIF e WebP de até 5 MB).
     *
     * @param string $path     Pasta relativa a public; aceita pontos como separador ('platform.avatar').
     * @param string $fileName Nome do arquivo de destino.
     * @param int    $width    Largura final, em pixels.
     * @param int    $height   Altura final, em pixels.
     * @param int    $quality  Qualidade WebP (0–100).
     * @return bool false se o arquivo, o caminho ou a imagem forem inválidos.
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
     * Move o arquivo, sem conversão, para uma pasta de public (limite de 5 MB).
     *
     * @param string            $path         Pasta relativa a public.
     * @param string            $fileName     Nome do arquivo de destino; a extensão é validada.
     * @param list<string>      $allowedExts  Extensões permitidas.
     * @param list<string>|null $allowedMimes MIMEs permitidos; null usa os de imagem
     *                                         (e application/pdf, se 'pdf' estiver em $allowedExts).
     * @return bool Resultado de move_uploaded_file().
     * @throws \Exception Se a extensão, o MIME ou o tamanho não forem permitidos.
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
     * Indica se o arquivo está dentro do limite de tamanho.
     *
     * @param int $maxMb Tamanho máximo, em MB.
     */
    public function is_valid_size(int $maxMb = 2): bool
    {
        return $this->file['size'] <= ($maxMb * 1024 * 1024);
    }

    /**
     * Indica se o MIME real do arquivo (detectado pelo conteúdo) está na lista.
     *
     * @param list<string> $allowed MIMEs permitidos.
     */
    public function is_valid_mime(array $allowed = ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/jpg']): bool
    {
        // finfo lê os bytes do arquivo, sem confiar no MIME informado pelo navegador
        $finfo    = new \finfo(FILEINFO_MIME_TYPE);
        $realMime = $finfo->file($this->file['tmp_name']);

        return in_array($realMime, $allowed, true);
    }

    /**
     * Remove um arquivo do diretório public.
     *
     * @param string|null $path Caminho relativo a public (ex.: 'platform/avatar/foto.webp').
     * @return bool true se o arquivo existia e foi removido.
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
     * Gera um arquivo por canal, no nome esperado pelo cliente: b{grupo}{canal}{guilda}.bmp
     * (ex.: b03000012.bmp). Limite de 2 MB.
     *
     * @param string    $path        Pasta relativa a public (ex.: 'guilds').
     * @param int       $guildId     ID da guilda.
     * @param int       $serverGroup Grupo do servidor.
     * @param list<int> $channels    Canais para os quais o arquivo é gerado.
     * @return bool true se todos os arquivos foram gravados.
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
