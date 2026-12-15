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
     * Returns the base path of the framework configuration directory.
     */
    protected static function get_config_base_path(): string
    {
        // Root of the consuming project (not the engine folder, which may live in vendor/).
        $root = \MUCRM\engine\core\kernel::base_path();

        return ($root !== '' ? $root : dirname(__DIR__, 4)) . '/config';
    }

    /**
     * Safely changes a single key in a PHP configuration file.
     */
    public static function set(string $keyPath, $newValue): bool
    {
        return self::set_many([$keyPath => $newValue]);
    }

    /**
     * Changes several values in configuration files, opening and saving each file once per batch.
     *
     * @param array $data Associative array such as ['app.admin.username' => 'new_user', 'app.admin.password' => '123']
     * @return bool
     * @throws Exception
     */
    public static function set_many(array $data): bool
    {
        if (empty($data)) {
            return true;
        }

        // Group keys by file name so each file is opened only once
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

        // Process each file on its own, in a single batch
        foreach ($filesToUpdate as $fileName => $changes) {
            $filePath = $basePath . DIRECTORY_SEPARATOR . $fileName . '.php';
            $realFile = realpath($filePath);

            if ($realFile === false || !str_starts_with($realFile, $basePath . DIRECTORY_SEPARATOR)) {
                throw new Exception("O arquivo de configuração [{$fileName}.php] não foi encontrado.");
            }

            // Load the file into memory once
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

            // Apply every change for this file in memory, using references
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
                unset($current); // Drop the reference each cycle so it does not leak
            }

            // Export the changed block with modern [] syntax
            $exportedArray = var_export($config, true);
            $exportedArray = preg_replace("/\barray\s*\(/", '[', $exportedArray);
            $exportedArray = preg_replace("/\)(?=\s*(,|$))/", ']', $exportedArray);

            $exportedArray = rtrim($exportedArray);

            if (substr($exportedArray, -1) === ')') {
                $exportedArray = substr($exportedArray, 0, -1) . ']';
            }

            // Build the final contents of the whole file
            $finalContent = rtrim($headerComments) . "\n\nreturn " . $exportedArray . ";\n";

            // Write to disk once to close the batch
            if (file_put_contents($realFile, $finalContent, LOCK_EX) === false) {
                $success = false;
            }
        }

        return $success;
    }

    /**
     * Turns values coming from the request into the right native types.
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

            // Thousands separator (example: 32.767 -> 32767)
            if (strpos($trimmed, '.') !== false && ctype_digit(str_replace('.', '', $trimmed))) {
                $trimmed = str_replace('.', '', $trimmed);
            }

            if (ctype_digit($trimmed)) {
                return (int)$trimmed;
            }

            if (is_numeric($trimmed) && strpos($trimmed, '.') !== false) {
                return (float)$trimmed;
            }
        }

        return $value;
    }
}
