<?php

namespace MUCRM\engine\support;

use GdImage;

/**
 * An image open in memory, through PHP's GD extension: resizes, crops, converts, and saves.
 *
 *   $path = request()->file('photo')
 *       ->image()
 *       ->resize(1200)      // fits in 1200 px of width, without distorting
 *       ->webp()
 *       ->put('products');  // 'products/9f1c2e....webp' on the default disk
 *
 *   ->cover(400, 400)       // crops from the center and ends up exactly 400 x 400
 *   ->jpg(85) / ->png() / ->bmp()   // another format
 *
 * Phone photos come out the right way up: the rotation the camera wrote in the file (EXIF) is applied.
 * resize() never enlarges a small image.
 */
final class image
{
    /** Image types (MIME) that GD can open. */
    public const MIMES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/bmp', 'image/x-ms-bmp'];

    private GdImage $gd;

    /** Output format: webp, jpg, png, gif, or bmp. */
    private string $format;

    private int $quality;

    private function __construct(GdImage $gd, string $format)
    {
        $this->gd      = $gd;
        $this->format  = $format;
        $this->quality = $format === 'jpg' ? 85 : 80;
    }

    /**
     * Opens an image from the server disk (JPEG, PNG, GIF, WebP, or BMP).
     *
     * @throws \InvalidArgumentException When the file is not a valid image.
     */
    public static function open(string $file): self
    {
        $info = is_file($file) ? @getimagesize($file) : false;

        if ($info === false || !in_array($info['mime'], self::MIMES, true)) {
            throw new \InvalidArgumentException('O arquivo não é uma imagem JPG, PNG, GIF, WebP ou BMP.');
        }

        // A small file can hold a huge image (for example 20000 x 20000) that would use up all the memory.
        if ($info[0] * $info[1] > 40_000_000) {
            throw new \InvalidArgumentException('Imagem grande demais (máximo de 40 megapixels).');
        }

        // When PHP runs out of memory the request ends with no useful message, so refuse before opening.
        if (!self::fits_in_memory($info[0] * $info[1])) {
            throw new \InvalidArgumentException('Imagem grande demais para a memória do servidor (memory_limit).');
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
     * Tells whether the image fits in PHP's memory_limit. An open image uses 4 bytes per pixel.
     * Only the GD that comes with PHP counts toward that limit; for another one, always true.
     */
    private static function fits_in_memory(int $pixels): bool
    {
        $setting = trim((string) ini_get('memory_limit'));
        $limit   = (int) $setting;

        if ($limit <= 0 || GD_BUNDLED !== 1) {
            return true;
        }

        $limit *= match (strtolower(substr($setting, -1))) {
            'g'     => 1024 ** 3,
            'm'     => 1024 ** 2,
            'k'     => 1024,
            default => 1,
        };

        return memory_get_usage() + $pixels * 4 < $limit;
    }

    /**
     * Opens an image from the contents of a file (for example storage::get()).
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

    /** Width, in pixels. */
    public function width(): int
    {
        return imagesx($this->gd);
    }

    /** Height, in pixels. */
    public function height(): int
    {
        return imagesy($this->gd);
    }

    /**
     * Shrinks the image to fit in width x height, without distorting it.
     * Without a height, only the width is limited. An image smaller than the limit stays as it is.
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
     * Fills exactly width x height and crops what is left over around the center
     * (square product photos, banners). A smaller image is enlarged only as much as needed.
     */
    public function cover(int $width, int $height): self
    {
        $sourceRatio = $this->width() / $this->height();
        $targetRatio = $width / $height;

        if ($sourceRatio > $targetRatio) {
            // Wider than the target: crop the sides.
            $cropHeight = $this->height();
            $cropWidth  = (int) round($cropHeight * $targetRatio);
        } else {
            // Taller: crop the top and bottom.
            $cropWidth  = $this->width();
            $cropHeight = (int) round($cropWidth / $targetRatio);
        }

        $x = (int) floor(($this->width() - $cropWidth) / 2);
        $y = (int) floor(($this->height() - $cropHeight) / 2);

        return $this->resample($x, $y, $cropWidth, $cropHeight, $width, $height);
    }

    /** Chooses WebP (smaller file; current browsers all display it). */
    public function webp(int $quality = 80): self
    {
        return $this->format('webp', $quality);
    }

    /** Chooses JPEG (a transparent background becomes white). */
    public function jpg(int $quality = 85): self
    {
        return $this->format('jpg', $quality);
    }

    /** Chooses PNG (no quality is lost). */
    public function png(): self
    {
        return $this->format('png', 100);
    }

    /**
     * Chooses uncompressed 24-bit BMP (a transparent background becomes white).
     * For old programs that only read bitmaps.
     */
    public function bmp(): self
    {
        return $this->format('bmp', 100);
    }

    /** Extension of the output format (webp, jpg, png, gif, bmp). */
    public function extension(): string
    {
        return $this->format;
    }

    /**
     * Returns the contents of the image file, in the chosen format.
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
     * Saves the image in storage, inside the folder, and returns the path to keep in the database.
     *
     * @param string      $folder Folder on the disk ('products').
     * @param string|null $name   Name without an extension; null generates a random name.
     * @param string|null $disk   Disk from config/storage.php; null uses the default.
     */
    public function put(string $folder, ?string $name = null, ?string $disk = null): string
    {
        $name ??= bin2hex(random_bytes(16));
        $name   = pathinfo(basename($name), PATHINFO_FILENAME);

        return storage::put(trim($folder, '/') . '/' . $name . '.' . $this->format, $this->encode(), $disk);
    }

    /**
     * Saves the image to a file on the server (absolute path), outside storage.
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
     * Copies a piece of the image (x, y, width, height) to a new image of the final size.
     */
    private function resample(int $x, int $y, int $width, int $height, int $newWidth, int $newHeight): self
    {
        $canvas = self::canvas($newWidth, $newHeight);

        imagecopyresampled($canvas, $this->gd, 0, 0, $x, $y, $newWidth, $newHeight, $width, $height);

        $this->gd = $canvas;

        return $this;
    }

    /**
     * Rotates or flips the photo as the camera or phone recorded in the file (EXIF Orientation).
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
     * Returns a copy with a white background (JPEG has no transparency).
     */
    private function flatten(): GdImage
    {
        $canvas = imagecreatetruecolor($this->width(), $this->height());
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
        imagecopy($canvas, $this->gd, 0, 0, 0, 0, $this->width(), $this->height());

        return $canvas;
    }

    /**
     * Creates an empty transparent image of this size.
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
     * Converts a PNG/GIF limited to 256 colors to full color, so resizing does not lose colors.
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
