<?php

namespace MUCRM\engine\support;

use Exception;
use MUCRM\engine\support\config\config;

/**
 * Class session_provider
 *
 * Gerencia a camuflagem e validação da licença MUCRM.
 * Esconde os dados reais em um arquivo de cache volumoso para evitar auditoria manual.
 *
 * @package App\mucrm\engine\support
 */
class session_provider
{
    /**
     * Prefixo discreto para identificar a linha real no meio do lixo.
     *
     * @var string
     */
    private const SECRET_PREFIX = "SESSION_META_";

    /**
     * Quantidade de linhas de lixo geradas para camuflagem.
     * Mantém ofuscação sem custo absurdo de CPU no refresh (somente no vencimento / purge).
     *
     * @var int
     */
    private const PADDING_LINES = 48;

    /**
     * Recupera a Master Key do ambiente.
     *
     * @return string A chave mestra para assinatura da licença.
     */
    private static function get_master_key(): string
    {
        $key = config('system.license.master_key');

        if (!$key) {
            $key = config::get('system.license.master_key');
        }

        if (!$key) {
            throw new Exception("LICENSE_MASTER_KEY não configurada");
        }

        return (string) $key;
    }

    /**
     * Gera um arquivo camuflado com 500 linhas, escondendo a licença na linha 247.
     *
     * @param array<string, mixed> $data Os dados da licença a serem protegidos.
     * @return string O conteúdo final do arquivo ofuscado.
     */
    public static function generate(array $data): string
    {
        $payload = json_encode($data);

        // Assinatura para impedir que o cara mude a data de expiração no texto
        $signature = hash_hmac('sha256', $payload, self::get_master_key());

        // Compacta e encripta em base64
        $realData = base64_encode(gzcompress($payload . '||' . $signature));

        $lines = [];

        for ($i = 0; $i < self::PADDING_LINES; $i++) {
            // Gera strings hexadecimais aleatórias que parecem IDs de sessão
            $lines[] = bin2hex(random_bytes(32));
        }

        // Esconde a joia da coroa em uma linha específica
        $hideAt         = min(23, self::PADDING_LINES - 1);
        $lines[$hideAt] = self::SECRET_PREFIX . $realData;

        return implode("\n", $lines);
    }

    /**
     * Valida o arquivo, ignora o lixo e extrai a licença real.
     *
     * @param string $filePath O caminho para o arquivo de sessão camuflado.
     * @return array<string, mixed> Os dados decodificados e validados da licença.
     * @throws Exception Se o arquivo não existir, for inválido, adulterado ou estiver expirado.
     */
    public static function validate(string $filePath): array
    {
        if (!file_exists($filePath)) {
            throw new Exception("MUCRM Core: Session meta data missing.", 500);
        }

        $lines          = file($filePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $encodedPayload = null;

        foreach ($lines as $line) {
            if (str_starts_with($line, self::SECRET_PREFIX)) {
                $encodedPayload = str_replace(self::SECRET_PREFIX, '', $line);

                break;
            }
        }

        if (!$encodedPayload) {
            throw new Exception("MUCRM Core: Runtime integrity failure.", 500);
        }

        try {
            $raw = gzuncompress(base64_decode($encodedPayload));

            if ($raw === false) {
                throw new Exception();
            }
        } catch (Exception $e) {
            throw new Exception("MUCRM Core: Meta data corrupted.", 500);
        }

        $parts = explode('||', $raw);

        if (count($parts) !== 2) {
            throw new Exception("MUCRM Core: Invalid meta structure.", 500);
        }

        [$payload, $signature] = $parts;

        // Verifica se a assinatura bate com a Master Key do .env
        $expected = hash_hmac('sha256', $payload, self::get_master_key());

        if (!hash_equals($expected, $signature)) {
            throw new Exception("MUCRM Core: Tamper detected in session meta!", 500);
        }

        $data = json_decode($payload, true);

        // Executa as travas de domínio e tempo
        self::run_security_checks($data);

        return $data;
    }

    /**
     * Bloqueios de segurança: Domínio e Data.
     *
     * @param array<string, mixed> $data Os dados decodificados da licença.
     * @return void
     * @throws Exception Se o domínio for não autorizado ou se a licença estiver expirada.
     */
    protected static function run_security_checks(array $data): void
    {
        try {
            $currentHost = strtolower(url_manager::get_domain());
        } catch (\Throwable $e) {
            $currentHost = strtolower(preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? 'localhost'));
        }

        $currentHost = preg_replace('/:\d+$/', '', $currentHost);

        // Trava de Domínio (Libera em localhost/IP local para dev)
        if ($currentHost !== 'localhost' && $currentHost !== '127.0.0.1' && $currentHost !== '::1' && !empty($data['domain'])) {
            $licensed = strtolower(preg_replace('/:\d+$/', '', (string) $data['domain']));

            $localAliases = ['localhost', '127.0.0.1', '::1'];
            $bothLocal    = in_array($currentHost, $localAliases, true) || in_array($licensed, $localAliases, true);

            // Em ambiente local, não fica rebatendo o endpoint por mismatch localhost ↔ IP
            $envLocal = ((string) config('system.environment', 'local')) === 'local'
                && (filter_var($currentHost, FILTER_VALIDATE_IP) !== false);

            $ok = ($currentHost === $licensed)
                || str_ends_with($currentHost, '.' . $licensed)
                || ($bothLocal && in_array($licensed, $localAliases, true) && (
                    in_array($currentHost, $localAliases, true) || $envLocal
                ));

            if (!$ok) {
                throw new Exception("MUCRM: Seu domínio não está autorizado a usar esta licença.", 403);
            }
        }

        // Trava de Expiração
        if (!empty($data['expires'])) {
            if (time() > strtotime($data['expires'])) {
                throw new Exception("MUCRM: Sua licença expirou em {$data['expires']}.", 402);
            }
        }
    }

    /**
     * Verifica se um recurso/módulo está habilitado no runtime atual.
     */
    public static function has_feature(string $featureName): bool
    {
        return session_features::has_plugin($featureName);
    }
}
