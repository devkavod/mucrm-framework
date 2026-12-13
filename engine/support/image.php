<?php

namespace MUCRM\engine\support;

use GdImage;

/**
 * Imagem em memória (GD): redimensiona, corta, converte e grava no storage.
 *
 *   $path = request()->file('photo')
 *       ->image()
 *       ->resize(1200)      // cabe em 1200 px de largura, sem distorcer
 *       ->webp()
 *       ->put('products');  // 'products/9f1c2e....webp' no disco padrão
 *
 *   ->cover(400, 400)       // corta no centro e fica exatamente 400 x 400
 *   ->jpg(85) / ->png() / ->bmp()   // outro formato
 *
 * Fotos de celular já chegam na posição certa (a rotação do EXIF é aplicada).
 * Nunca aumenta uma imagem pequena.
 */
final class image
{
    /** MIMEs que o GD abre. */
    public const MIMES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/bmp', 'image/x-ms-bmp'];

    private GdImage $gd;

    /** Formato de saída: webp, jpg, png, gif ou bmp. */
    private string $format;

    private int $quality;

    private function __construct(GdImage $gd, string $format)
    {
        $this->gd      = $gd;
        $this->format  = $format;
        $this->quality = $format === 'jpg' ? 85 : 80;
    }

    /**
     * Abre uma imagem do disco do servidor (JPEG, PNG, GIF, WebP ou BMP).
     *
     * @throws \InvalidArgumentException Se o arquivo não for uma imagem válida.
     */
    public static function open(string $file): self
    {
        $info = is_file($file) ? @getimagesize($file) : false;

        if ($info === false || !in_array($info['mime'], self::MIMES, true)) {
            throw new \InvalidArgumentException('O arquivo não é uma imagem JPG, PNG, GIF, WebP ou BMP.');
        }

        // Proteção contra "bombas" de pixels (ex.: 20000 x 20000) que estouram a memória.
        if ($info[0] * $info[1] > 40_000_000) {
            throw new \InvalidArgumentException('Imagem grande demais (máximo de 40 megapixels).');
        }

        $gd = match ($info['mime']) {
            'image/jpeg' => @imagecreatefromjpeg($file),
            'image/png'  => @imagecreatefrompng($file),
            'image/gif'  => @imagecreatefromgif($file),
            'image/webp' => @imagecreatefromwebp($file),
            'image/bmp', 'image/x-ms-bmp' => @imagecreatefrombmp($file),
        };

        if (!$gd instanceof GdImage) {
            throw new \InvalidArgumentException('Não foi possível ler a imagem.');
        }

        $format = match ($info['mime']) {
            'image/jpeg' => 'jpg',
            'image/png'  => 'png',
            'image/gif'  => 'gif',
            'image/webp' => 'webp',
            'image/bmp', 'image/x-ms-bmp' => 'bmp',
        };

        $image = new self(self::true_color($gd), $format);

        if ($info['mime'] === 'image/jpeg') {
            $image->apply_exif_orientation($file);
        }

        return $image;
    }

    /**
     * Abre uma imagem a partir dos bytes (ex.: storage::get()).
     */
    public static function from_string(string $bytes): self
    {
        $temp = tempnam(sys_get_temp_dir(), 'mucrm_img_');

        try {
            file_put_contents($temp, $bytes);

            return self::open($temp);
        } finally {
            @unlink($temp);
        }
    }

    public function width(): int
    {
        return imagesx($this->gd);
    }

    public function height(): int
    {
        return imagesy($this->gd);
    }

    /**
     * Diminui para caber em largura x altura, mantendo a proporção.
     * Sem altura, limita só a largura. Imagem menor que o limite fica como está.
     */
    public function resize(int $width, ?int $height = null): self
    {
        $scale = $width / $this->width();

        if ($height !== null) {
            $scale = min($scale, $height / $this->height());
        }

        if ($scale >= 1) {
            return $this;
        }

        $newWidth  = max(1, (int) round($this->width() * $scale));
        $newHeight = max(1, (int) round($this->height() * $scale));

        return $this->resample(0, 0, $this->width(), $this->height(), $newWidth, $newHeight);
    }

    /**
     * Preenche exatamente largura x altura, cortando as sobras no centro
     * (fotos quadradas de vitrine, banners). Imagem menor é ampliada só o necessário.
     */
    public function cover(int $width, int $height): self
    {
        $sourceRatio = $this->width() / $this->height();
        $targetRatio = $width / $height;

        if ($sourceRatio > $targetRatio) {
            // Mais larga que o destino: corta as laterais.
            $cropHeight = $this->height();
            $cropWidth  = (int) round($cropHeight * $targetRatio);
        } else {
            // Mais alta: corta em cima e embaixo.
            $cropWidth  = $this->width();
            $cropHeight = (int) round($cropWidth / $targetRatio);
        }

        $x = (int) floor(($this->width() - $cropWidth) / 2);
        $y = (int) floor(($this->height() - $cropHeight) / 2);

        return $this->resample($x, $y, $cropWidth, $cropHeight, $width, $height);
    }

    /** Grava em WebP (menor arquivo; todos os navegadores atuais exibem). */
    public function webp(int $quality = 80): self
    {
        return $this->format('webp', $quality);
    }

    /** Grava em JPEG (o fundo transparente vira branco). */
    public function jpg(int $quality = 85): self
    {
        return $this->format('jpg', $quality);
    }

    /** Grava em PNG (sem perda). */
    public function png(): self
    {
        return $this->format('png', 100);
    }

    /**
     * Grava em BMP de 24 bits, sem compressão (o fundo transparente vira branco).
     * Para clientes e sistemas legados que só leem bitmap.
     */
    public function bmp(): self
    {
        return $this->format('bmp', 100);
    }

    /** Extensão do formato de saída (webp, jpg, png, gif, bmp). */
    public function extension(): string
    {
        return $this->format;
    }

    /**
     * Bytes da imagem no formato escolhido.
     */
    public function encode(): string
    {
        ob_start();

        $ok = match ($this->format) {
            'webp' => imagewebp($this->gd, null, $this->quality),
            'jpg'  => imagejpeg($this->flatten(), null, $this->quality),
            'png'  => imagepng($this->gd, null, 6),
            'gif'  => imagegif($this->gd),
            'bmp'  => imagebmp($this->flatten(), null, false),
        };

        $bytes = (string) ob_get_clean();

        if (!$ok || $bytes === '') {
            throw new \RuntimeException("Não foi possível gerar a imagem {$this->format}.");
        }

        return $bytes;
    }

    /**
     * Grava no storage, dentro da pasta, e devolve o caminho para guardar no banco.
     *
     * @param string      $folder Pasta no disco ('products').
     * @param string|null $name   Nome sem extensão; null gera um nome aleatório.
     * @param string|null $disk   Disco de config/storage.php; null usa o padrão.
     */
    public function put(string $folder, ?string $name = null, ?string $disk = null): string
    {
        $name ??= bin2hex(random_bytes(16));
        $name   = pathinfo(basename($name), PATHINFO_FILENAME);

        return storage::put(trim($folder, '/') . '/' . $name . '.' . $this->format, $this->encode(), $disk);
    }

    /**
     * Grava num arquivo do servidor (caminho absoluto), fora do storage.
     */
    public function save(string $file): void
    {
        if (file_put_contents($file, $this->encode()) === false) {
            throw new \RuntimeException("Não foi possível gravar {$file}.");
        }
    }

    private function format(string $format, int $quality): self
    {
        $this->format  = $format;
        $this->quality = max(0, min(100, $quality));

        return $this;
    }

    /**
     * Copia o recorte (x, y, largura, altura) para uma tela nova do tamanho final.
     */
    private function resample(int $x, int $y, int $width, int $height, int $newWidth, int $newHeight): self
    {
        $canvas = self::canvas($newWidth, $newHeight);

        imagecopyresampled($canvas, $this->gd, 0, 0, $x, $y, $newWidth, $newHeight, $width, $height);

        $this->gd = $canvas;

        return $this;
    }

    /**
     * Gira/espelha a foto conforme a tag Orientation do EXIF (câmeras e celulares).
     */
    private function apply_exif_orientation(string $file): void
    {
        if (!function_exists('exif_read_data')) {
            return;
        }

        $orientation = (int) ((@exif_read_data($file))['Orientation'] ?? 1);

        $rotate = match ($orientation) {
            3, 4 => 180,
            5, 6 => -90,
            7, 8 => 90,
            default => 0,
        };

        if ($rotate !== 0) {
            $rotated = imagerotate($this->gd, $rotate, 0);

            if ($rotated instanceof GdImage) {
                $this->gd = $rotated;
            }
        }

        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($this->gd, IMG_FLIP_HORIZONTAL);
        }
    }

    /**
     * Cópia com fundo branco (JPEG não tem transparência).
     */
    private function flatten(): GdImage
    {
        $canvas = imagecreatetruecolor($this->width(), $this->height());
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
        imagecopy($canvas, $this->gd, 0, 0, 0, 0, $this->width(), $this->height());

        return $canvas;
    }

    /**
     * Tela transparente do tamanho pedido.
     */
    private static function canvas(int $width, int $height): GdImage
    {
        $canvas = imagecreatetruecolor($width, $height);
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        imagefill($canvas, 0, 0, imagecolorallocatealpha($canvas, 0, 0, 0, 127));

        return $canvas;
    }

    /**
     * PNG/GIF com paleta viram true color (para redimensionar sem perder cores).
     */
    private static function true_color(GdImage $gd): GdImage
    {
        if (imageistruecolor($gd)) {
            imagesavealpha($gd, true);

            return $gd;
        }

        $canvas = self::canvas(imagesx($gd), imagesy($gd));
        imagealphablending($canvas, true);
        imagecopy($canvas, $gd, 0, 0, 0, 0, imagesx($gd), imagesy($gd));
        imagealphablending($canvas, false);

        return $canvas;
    }
}
