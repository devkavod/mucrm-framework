<?php

namespace MUCRM\engine\support\config;

use Exception;

/**
 * Writes values into config/ files (used by the settings screens).
 *
 *   config_write::set('system.theme', 'muvoke');
 *   config_write::set_many(['system.mail.host' => 'smtp.example.com', 'system.mail.port' => 587]);
 *
 * The first segment of the key is the file (system → config/system.php).
 */
class config_write
{
    /**
     * Returns the project's config folder.
     */
    protected static function get_config_base_path(): string
    {
        // Root of the project, not of the framework (which may be inside vendor/).
        $root = \MUCRM\engine\core\kernel::base_path();

        return ($root !== '' ? $root : dirname(__DIR__, 4)) . '/config';
    }

    /**
     * Changes one setting in its config/ file.
     *
     * @param string $keyPath File and name of the setting ('system.theme').
     * @return bool
     * @throws Exception See set_many().
     */
    public static function set(string $keyPath, $newValue): bool
    {
        return self::set_many([$keyPath => $newValue]);
    }

    /**
     * Changes several settings. Each file is opened and saved only once.
     *
     * @param array $data Setting => new value: ['app.admin.username' => 'new_user', 'app.admin.password' => '123']
     * @return bool
     * @throws Exception
     */
    public static function set_many(array $data): bool
    {
        if (empty($data)) {
            return true;
        }

        // Group the settings by file, so each file is opened only once.
        $filesToUpdate = [];

        foreach ($data as $keyPath => $value) {
            $parts        = explode('.', $keyPath);
            $fileName     = array_shift($parts); // e.g. 'app'
            $internalPath = implode('.', $parts); // e.g. 'admin.username'

            if (!is_string($fileName) || !preg_match('/^[a-zA-Z0-9_]+$/', $fileName)) {
                throw new Exception("Nome de arquivo de configuração inválido.");
            }

            $filesToUpdate[$fileName][$internalPath] = $value;
        }

        $success  = true;
        $basePath = realpath(self::get_config_base_path());

        if ($basePath === false) {
            throw new Exception("Diretório de configuração indisponível.");
        }

        // Change one file at a time.
        foreach ($filesToUpdate as $fileName => $changes) {
            $filePath = $basePath . DIRECTORY_SEPARATOR . $fileName . '.php';
            $realFile = realpath($filePath);

            if ($realFile === false || !str_starts_with($realFile, $basePath . DIRECTORY_SEPARATOR)) {
                throw new Exception("O arquivo de configuração [{$fileName}.php] não foi encontrado.");
            }

            // Read the file.
            $config = include $realFile;

            if (!is_array($config)) {
                throw new Exception("O arquivo [{$fileName}.php] não retorna um array válido.");
            }

            // Keep the comments at the top of the file
            $originalContent = file_get_contents($realFile);

            // The file is rewritten in full: each env('...') would become today's value,
            // and .env passwords would land in the file, which goes into Git.
            if (preg_match('/\benv\s*\(/', (string) $originalContent)) {
                throw new Exception("O arquivo [{$fileName}.php] lê valores do .env (env()). Mude o valor no .env.");
            }
            $headerComments  = '';

            if (preg_match('/^\s*<\?php.*?\s*\n\s*(return\s*\[|\[)/s', $originalContent, $matches)) {
                $headerComments = strstr($originalContent, $matches[1], true);
            }

            if (empty($headerComments)) {
                $headerComments = "<?php\n\n";
            }

            // Apply every change of this file in memory.
            foreach ($changes as $internalPath => $newValue) {
                $newValue = self::normalize_value($newValue);
                $parts    = explode('.', $internalPath);

                $current = &$config;

                foreach ($parts as $key) {
                    if (!isset($current[$key]) || !is_array($current[$key])) {
                        $current[$key] = [];
                    }
                    $current = &$current[$key];
                }
                $current = $newValue;
                unset($current); // Forget the reference, or the next change would write in the wrong place.
            }

            // Contents of the whole file.
            $finalContent = rtrim($headerComments) . "\n\nreturn " . self::to_php($config) . ";\n";

            // Save the file.
            if (file_put_contents($realFile, $finalContent, LOCK_EX) === false) {
                $success = false;
            }
        }

        return $success;
    }

    /**
     * Turns text from a form into the right type: 'true' becomes true, '587' becomes 587.
     */
    protected static function normalize_value($value)
    {
        if (is_array($value)) {
            return array_map([self::class, 'normalize_value'], $value);
        }

        if (is_string($value)) {
            $trimmed = trim($value);

            if (strtolower($trimmed) === 'true') {
                return true;
            }

            if (strtolower($trimmed) === 'false') {
                return false;
            }

            // Dots as thousands separators (example: 32.767 → 32767). An IP is not a number.
            if (preg_match('/^[1-9]\d{0,2}(\.\d{3})+$/', $trimmed) && filter_var($trimmed, FILTER_VALIDATE_IP) === false) {
                $trimmed = str_replace('.', '', $trimmed);
            }

            // '0123' stays text: as a number it would lose the zero.
            if ((string) (int) $trimmed === $trimmed && ctype_digit($trimmed)) {
                return (int) $trimmed;
            }

            if (is_numeric($trimmed) && strpos($trimmed, '.') !== false) {
                return (float)$trimmed;
            }
        }

        return $value;
    }

    /** Writes a value as PHP code, with [] for arrays. Text is written exactly as it is. */
    private static function to_php(mixed $value, string $indent = ''): string
    {
        if (!is_array($value)) {
            return var_export($value, true);
        }

        if ($value === []) {
            return '[]';
        }

        $lines = '';

        foreach ($value as $key => $item) {
            $lines .= $indent . '    ' . (array_is_list($value) ? '' : var_export($key, true) . ' => ')
                . self::to_php($item, $indent . '    ') . ",\n";
        }

        return "[\n" . $lines . $indent . ']';
    }
}
