<?php

namespace MUCRM\engine\support;

/**
 * A file sent by upload ($_FILES).
 *
 *   // Image: resize, convert, and write to storage (public/uploads or S3).
 *   $path = request()->file('photo')->image()->resize(1200)->webp()->put('products');
 *
 *   // Another file (PDF, spreadsheet, ...): stored as it arrived, with a random name.
 *   $path = request()->file('manual')->put('manuals');
 *
 *   // Several files (images[] field):
 *   foreach (request()->files('images') as $file) { ... }
 *
 *   storage::url($path);   // URL for the page
 *
 * These methods write straight into public/:
 *
 *   $file = uploaded_file::resolve('avatar');
 *
 *   if ($file && $file->store_as_webp('platform/avatar', $user->id . '.webp', 256, 256)) {
 *       // saved in public/platform/avatar/
 *   }
 *
 * Destinations are always relative to the public folder and checked by safe_public_path()
 * (absolute paths and '..' are refused). The MIME is checked from the real file
 * contents, not from what the browser reported.
 */
class uploaded_file
{
    /**
     * Types put() accepts, by extension. The stored extension comes from the real file
     * contents, never from the submitted name: a .php disguised as .jpg is refused.
     * Left out on purpose: html, svg, js, and anything executable.
     */
    public const MIME_BY_EXTENSION = [
        'jpg'  => 'image/jpeg',
        'png'  => 'image/png',
        'gif'  => 'image/gif',
        'webp' => 'image/webp',
        'avif' => 'image/avif',
        'pdf'  => 'application/pdf',
        'txt'  => 'text/plain',
        'csv'  => 'text/csv',
        'zip'  => 'application/zip',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'doc'  => 'application/msword',
        'xls'  => 'application/vnd.ms-excel',
        'mp3'  => 'audio/mpeg',
        'ogg'  => 'audio/ogg',
        'mp4'  => 'video/mp4',
        'webm' => 'video/webm',
    ];

    /**
     * A $_FILES entry (name, type, tmp_name, error, size).
     *
     * @var array<string, mixed>
     */
    protected array $file;

    /** true when it came from from_path() (a file already on the server). */
    protected bool $local = false;

    /**
     * @param array<string, mixed> $file A $_FILES entry. Prefer uploaded_file::resolve().
     */
    public function __construct(array $file)
    {
        $this->file = $file;
    }

    /**
     * Whether the request brought the file, uploaded with no error.
     *
     * @param string $key Field name in $_FILES.
     */
    public static function has(string $key): bool
    {
        return isset($_FILES[$key]) &&
            $_FILES[$key]['error'] !== UPLOAD_ERR_NO_FILE &&
            $_FILES[$key]['error'] === UPLOAD_ERR_OK;
    }

    /**
     * Builds the instance from $_FILES.
     *
     * @param string $key Field name in $_FILES.
     * @return self|null null when the file was not sent or arrived with an error.
     */
    public static function resolve(string $key): ?self
    {
        if (!self::has($key)) {
            return null;
        }

        return new self($_FILES[$key]);
    }

    /**
     * Every file of a multiple field (<input type="file" name="images[]" multiple>).
     * A single field is accepted too. Files with an error or empty ones are left out.
     *
     * @return list<self>
     */
    public static function many(string $key): array
    {
        $entry = $_FILES[$key] ?? null;

        if (!is_array($entry) || !isset($entry['error'])) {
            return [];
        }

        if (!is_array($entry['error'])) {
            return $entry['error'] === UPLOAD_ERR_OK ? [new self($entry)] : [];
        }

        $files = [];

        foreach ($entry['error'] as $index => $error) {
            if ($error !== UPLOAD_ERR_OK) {
                continue;
            }

            $files[] = new self([
                'name'     => $entry['name'][$index] ?? '',
                'type'     => $entry['type'][$index] ?? '',
                'tmp_name' => $entry['tmp_name'][$index] ?? '',
                'error'    => $error,
                'size'     => $entry['size'][$index] ?? 0,
            ]);
        }

        return $files;
    }

    /**
     * Lets you use a file already on the server as if it had been uploaded (imports, tests).
     */
    public static function from_path(string $path, ?string $name = null): self
    {
        if (!is_file($path)) {
            throw new \InvalidArgumentException("Arquivo não encontrado: {$path}");
        }

        $file = new self([
            'name'     => $name ?? basename($path),
            'type'     => '',
            'tmp_name' => $path,
            'error'    => UPLOAD_ERR_OK,
            'size'     => (int) filesize($path),
        ]);

        $file->local = true;

        return $file;
    }

    /**
     * Opens the file as an image so it can be resized, converted, and stored.
     *
     *   $path = $file->image()->cover(1200, 1200)->webp()->put('products');
     *
     * @throws \InvalidArgumentException When it is not a JPG, PNG, GIF, WebP, or BMP image.
     */
    public function image(): image
    {
        return image::open($this->source_path());
    }

    /**
     * Stores the file as it arrived, with a random name, and returns the path in storage.
     * The extension comes from the real contents (MIME_BY_EXTENSION).
     *
     *   $path = request()->file('manual')->put('manuals');   // 'manuals/3f9a....pdf'
     *
     * @param string      $folder Folder on the disk.
     * @param string|null $name   Name without an extension; null generates a random one.
     * @param string|null $disk   Disk from config/storage.php; null uses the default.
     * @throws \InvalidArgumentException When the file type is not accepted.
     */
    public function put(string $folder, ?string $name = null, ?string $disk = null): string
    {
        $source    = $this->source_path();
        $mime      = (new \finfo(FILEINFO_MIME_TYPE))->file($source) ?: '';
        $extension = $this->extension_for($mime);

        if ($extension === null) {
            throw new \InvalidArgumentException("Tipo de arquivo não permitido ({$mime}).");
        }

        $name ??= bin2hex(random_bytes(16));
        $name   = pathinfo(basename($name), PATHINFO_FILENAME);

        return storage::put_file(trim($folder, '/') . '/' . $name . '.' . $extension, $source, $disk);
    }

    /**
     * File size, in bytes.
     */
    public function size(): int
    {
        return (int) ($this->file['size'] ?? 0);
    }

    /**
     * Returns the extension that goes with the real file type. PHP cannot tell CSV from plain
     * text, so for those two the extension of the name is used.
     */
    private function extension_for(string $mime): ?string
    {
        $fromName = $this->get_client_original_extension();

        if ($mime === 'text/plain' && in_array($fromName, ['txt', 'csv'], true)) {
            return $fromName;
        }

        if ($fromName !== '' && (self::MIME_BY_EXTENSION[$fromName] ?? null) === $mime) {
            return $fromName;
        }

        $extension = array_search($mime, self::MIME_BY_EXTENSION, true);

        return $extension === false ? null : $extension;
    }

    /**
     * Returns the path of the file to read: the uploaded one (checked with is_uploaded_file) or
     * the one given to from_path().
     */
    private function source_path(): string
    {
        $path = (string) ($this->file['tmp_name'] ?? '');

        if ($path === '' || !is_file($path) || (!$this->local && !is_uploaded_file($path))) {
            throw new \InvalidArgumentException('Arquivo de upload inválido.');
        }

        return $path;
    }

    /**
     * Returns the path of the file to read, or null when it is not a valid upload
     * (sent with an error, temp file gone, path that did not come from an upload).
     */
    public function readable_path(): ?string
    {
        try {
            return $this->source_path();
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Returns the real type (MIME), found by the contents of the file, or null when it cannot be read.
     */
    public function real_mime(): ?string
    {
        $path = $this->readable_path();

        if ($path === null) {
            return null;
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path);

        return is_string($mime) ? $mime : null;
    }

    /**
     * Returns the name the file had on the visitor's computer. Do not trust it: it can be anything.
     */
    public function get_client_original_name(): string
    {
        return $this->file['name'] ?? '';
    }

    /**
     * Returns the extension of the original name, in lower case.
     */
    public function get_client_original_extension(): string
    {
        return mb_strtolower(pathinfo($this->get_client_original_name(), PATHINFO_EXTENSION));
    }

    /**
     * Returns the real type (MIME) of the file, found by its contents.
     */
    public function get_mime_type_original(): string
    {
        $finfo = new \finfo(FILEINFO_MIME_TYPE);

        return $finfo->file($this->file['tmp_name']);
    }

    /**
     * Path of the upload's temporary file.
     *
     * @return string The path, or '' when it is not a valid upload.
     */
    public function get_real_path(): string
    {
        $path = $this->file['tmp_name'] ?? '';

        // Check that PHP really received this file in this request.
        if ($path && is_uploaded_file($path)) {
            return $path;
        }

        return '';
    }

    /**
     * Resizes the image and saves it as WebP (accepts JPEG, PNG, GIF, and WebP up to 5 MB).
     *
     * @param string $path     Folder relative to public; dots work as separators ('platform.avatar').
     * @param string $fileName Destination file name.
     * @param int    $width    Final width, in pixels.
     * @param int    $height   Final height, in pixels.
     * @param int    $quality  WebP quality (0–100).
     * @return bool false when the file, the path, or the image is invalid.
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

        return $success;
    }

    /**
     * Moves the file, with no conversion, into a public folder (5 MB limit).
     *
     * @param string            $path         Folder relative to public.
     * @param string            $fileName     Destination file name; the extension is checked.
     * @param list<string>      $allowedExts  Allowed extensions.
     * @param list<string>|null $allowedMimes Allowed MIMEs; null uses the image ones
     *                                         (and application/pdf, when 'pdf' is in $allowedExts).
     * @return bool Result of move_uploaded_file().
     * @throws \Exception When the extension, the MIME, or the size is not allowed.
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
     * Whether the file is within the size limit.
     *
     * @param int $maxMb Maximum size, in MB.
     */
    public function is_valid_size(int $maxMb = 2): bool
    {
        return $this->file['size'] <= ($maxMb * 1024 * 1024);
    }

    /**
     * Whether the file's real MIME (detected from the contents) is in the list.
     *
     * @param list<string> $allowed Allowed MIMEs.
     */
    public function is_valid_mime(array $allowed = ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/jpg']): bool
    {
        // finfo looks at the contents of the file, not at the type the browser said.
        $finfo    = new \finfo(FILEINFO_MIME_TYPE);
        $realMime = $finfo->file($this->file['tmp_name']);

        return in_array($realMime, $allowed, true);
    }

    /**
     * Removes a file from the public directory.
     *
     * @param string|null $path Path relative to public (for example 'platform/avatar/photo.webp').
     * @return bool true when the file existed and was removed.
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
}
