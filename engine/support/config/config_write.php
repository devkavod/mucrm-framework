<?php

namespace MUCRM\engine\support\config;

use Exception;

/**
 * Grava valores nos arquivos de config/ (usado pelos painéis de configuração).
 *
 *   config_write::set('system.theme', 'muvoke');
 *   config_write::set_many(['system.mail.host' => 'smtp.exemplo.com', 'system.mail.port' => 587]);
 *
 * O primeiro segmento da chave é o arquivo (system → config/system.php).
 */
class config_write
{
    /**
     * Retorna o caminho base do diretório de configurações do framework.
     */
    protected static function get_config_base_path(): string
    {
        // Raiz do projeto consumidor (não a pasta do engine, que pode estar em vendor/).
        $root = \MUCRM\engine\core\kernel::base_path();

        return ($root !== '' ? $root : dirname(__DIR__, 4)) . '/config';
    }

    /**
     * Altera com segurança o valor de uma única chave em um arquivo de configuração PHP.
     */
    public static function set(string $keyPath, $newValue): bool
    {
        return self::set_many([$keyPath => $newValue]);
    }

    /**
     * Altera múltiplos valores em arquivos de configuração abrindo e salvando o arquivo apenas 1 vez por lote.
     *
     * @param array $data Array associativo no formato ['app.admin.username' => 'novo_user', 'app.admin.password' => '123']
     * @return bool
     * @throws Exception
     */
    public static function set_many(array $data): bool
    {
        if (empty($data)) {
            return true;
        }

        // Agrupa as chaves pelo nome do arquivo para abrir cada arquivo apenas uma vez
        $filesToUpdate = [];

        foreach ($data as $keyPath => $value) {
            $parts        = explode('.', $keyPath);
            $fileName     = array_shift($parts); // Ex: 'app'
            $internalPath = implode('.', $parts); // Ex: 'admin.username'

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

        // Processa cada arquivo individualmente em lote único
        foreach ($filesToUpdate as $fileName => $changes) {
            $filePath = $basePath . DIRECTORY_SEPARATOR . $fileName . '.php';
            $realFile = realpath($filePath);

            if ($realFile === false || !str_starts_with($realFile, $basePath . DIRECTORY_SEPARATOR)) {
                throw new Exception("O arquivo de configuração [{$fileName}.php] não foi encontrado.");
            }

            // Abre o arquivo uma única vez para a memória
            $config = include $realFile;

            if (!is_array($config)) {
                throw new Exception("O arquivo [{$fileName}.php] não retorna um array válido.");
            }

            //  Preserva os comentários do topo do arquivo
            $originalContent = file_get_contents($realFile);

            // O arquivo é regravado inteiro: cada env('...') viraria o valor de agora, e
            // senhas do .env iriam parar no arquivo, que vai para o Git.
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

            //  Aplica TODAS as mudanças deste arquivo em memória usando referências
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
                unset($current); // Libera a referência por segurança a cada ciclo
            }

            // Exporta todo o bloco alterado para sintaxe moderna []
            $exportedArray = var_export($config, true);
            $exportedArray = preg_replace("/\barray\s*\(/", '[', $exportedArray);
            $exportedArray = preg_replace("/\)(?=\s*(,|$))/", ']', $exportedArray);

            $exportedArray = rtrim($exportedArray);

            if (substr($exportedArray, -1) === ')') {
                $exportedArray = substr($exportedArray, 0, -1) . ']';
            }

            // Monta o conteúdo final do arquivo completo
            $finalContent = rtrim($headerComments) . "\n\nreturn " . $exportedArray . ";\n";

            //  Escreve no disco apenas 1 vez para fechar o lote
            if (file_put_contents($realFile, $finalContent, LOCK_EX) === false) {
                $success = false;
            }
        }

        return $success;
    }

    /**
     * Normaliza os valores vindos do Request para seus tipos nativos corretos.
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

            // Formato de milhar (Ex: 32.767 -> 32767)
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
