<?php

namespace MUCRM\engine\support\validation;

use MUCRM\engine\support\uploaded_file;

/**
 * Arquivo enviado. O tipo vem do conteúdo (finfo), nunca do nome ou do que o navegador
 * informou: um .php renomeado para .pdf não passa em mimes:pdf.
 *
 *   'contract' => 'required|file|mimes:pdf|max_kb:5120',
 *   'logo'     => 'nullable|image|dimensions:min_width=200,max_width=2000',
 *   'photos.*' => 'image|max_kb:2048',
 *
 * Em request()->check() o arquivo de $_FILES entra sozinho no campo de mesmo nome.
 * Fora da requisição, passe um uploaded_file (uploaded_file::from_path() em importações).
 */
trait file_rules
{
    /** MIMEs de imagem aceitos por image (SVG fica de fora: pode carregar script). */
    private static array $imageMimes = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif', 'image/bmp', 'image/x-ms-bmp'];

    /** Extensões além das de uploaded_file::MIME_BY_EXTENSION, ou com mais de um MIME possível. */
    private static array $extraMimes = [
        'jpeg' => ['image/jpeg'],
        'bmp'  => ['image/bmp', 'image/x-ms-bmp'],
        // O finfo costuma ler CSV como text/plain.
        'csv'  => ['text/csv', 'text/plain', 'application/csv'],
        'xml'  => ['text/xml', 'application/xml'],
        'json' => ['application/json', 'text/plain'],
    ];

    /** Um arquivo legível chegou no campo. */
    private function rule_file(mixed $value, array $params, string $path): bool
    {
        return self::readable_file($value) !== null;
    }

    /** Imagem JPG, PNG, GIF, WebP, AVIF ou BMP, pelo conteúdo. */
    private function rule_image(mixed $value, array $params, string $path): bool
    {
        $file = self::readable_file($value);

        return $file !== null && in_array($file->real_mime(), self::$imageMimes, true);
    }

    /** Tipo pelas extensões permitidas (mimes:pdf,docx), conferido pelo conteúdo. */
    private function rule_mimes(mixed $value, array $params, string $path): bool
    {
        $file = self::readable_file($value);

        if ($file === null) {
            return false;
        }

        $allowed = [];

        foreach ($params as $extension) {
            $extension = strtolower(trim($extension));
            $mimes     = self::$extraMimes[$extension] ?? (isset(uploaded_file::MIME_BY_EXTENSION[$extension]) ? [uploaded_file::MIME_BY_EXTENSION[$extension]] : null);

            if ($mimes === null) {
                throw new \InvalidArgumentException("mimes: extensão [{$extension}] não reconhecida. Use mimetypes: com o MIME.");
            }

            array_push($allowed, ...$mimes);
        }

        return in_array($file->real_mime(), $allowed, true);
    }

    /** Tipo pelo MIME (mimetypes:application/pdf,image/png), conferido pelo conteúdo. */
    private function rule_mimetypes(mixed $value, array $params, string $path): bool
    {
        $file = self::readable_file($value);

        return $file !== null && in_array($file->real_mime(), array_map('trim', $params), true);
    }

    /** Tamanho máximo em KB (max_kb:5120 = 5 MB), pelo tamanho real do arquivo. */
    private function rule_max_kb(mixed $value, array $params, string $path): bool
    {
        $file = self::readable_file($value);

        if ($file === null) {
            return false;
        }

        $bytes = filesize((string) $file->readable_path());

        return $bytes !== false && $bytes <= (int) ($params[0] ?? 0) * 1024;
    }

    /**
     * Dimensões da imagem: width, height, min_width, max_width, min_height,
     * max_height e ratio (16/9 ou 1.5). Ex.: dimensions:min_width=200,ratio=1/1.
     */
    private function rule_dimensions(mixed $value, array $params, string $path): bool
    {
        $file = self::readable_file($value);
        $size = $file === null ? false : @getimagesize((string) $file->readable_path());

        if ($size === false || $size[0] < 1 || $size[1] < 1) {
            return false;
        }

        [$width, $height] = $size;

        foreach ($params as $param) {
            [$key, $expected] = array_map('trim', explode('=', $param, 2)) + [1 => ''];

            $ok = match ($key) {
                'width'      => $width === (int) $expected,
                'height'     => $height === (int) $expected,
                'min_width'  => $width >= (int) $expected,
                'max_width'  => $width <= (int) $expected,
                'min_height' => $height >= (int) $expected,
                'max_height' => $height <= (int) $expected,
                'ratio'      => self::matches_ratio($width, $height, $expected),
                default      => throw new \InvalidArgumentException("dimensions: parâmetro [{$key}] desconhecido."),
            };

            if (!$ok) {
                return false;
            }
        }

        return true;
    }

    // ------------------------------------------------------------------

    /**
     * uploaded_file legível, ou null. Aceita também a entrada crua de $_FILES.
     */
    private static function readable_file(mixed $value): ?uploaded_file
    {
        if (is_array($value) && isset($value['tmp_name'], $value['error']) && !is_array($value['error'])) {
            $value = $value['error'] === UPLOAD_ERR_OK ? new uploaded_file($value) : null;
        }

        if (!$value instanceof uploaded_file || $value->readable_path() === null) {
            return null;
        }

        return $value;
    }

    /** Proporção com folga de um pixel (1920x1081 ainda é 16/9). */
    private static function matches_ratio(int $width, int $height, string $expected): bool
    {
        if (str_contains($expected, '/')) {
            [$num, $den] = array_map('floatval', explode('/', $expected, 2));
            $ratio = $den > 0 ? $num / $den : 0.0;
        } else {
            $ratio = (float) $expected;
        }

        if ($ratio <= 0) {
            throw new \InvalidArgumentException("dimensions: ratio [{$expected}] inválido.");
        }

        return abs($width / $height - $ratio) <= 1 / (max($width, $height) + 1);
    }
}
