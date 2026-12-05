<?php

namespace MUCRM\engine\support;

use Exception;
use MUCRM\engine\support\config\config;

/**
 * Gera e valida o arquivo de licença assinado (formato legado).
 *
 * O framework não usa esta classe no boot: ela permanece para projetos que ainda
 * geram ou leem esse arquivo. A assinatura usa system.license.master_key.
 */
class session_provider
{
    /**
     * Prefixo da linha que contém os dados assinados.
     */
    private const SECRET_PREFIX = "SESSION_META_";

    /**
     * Quantidade de linhas do arquivo gerado.
     */
    private const PADDING_LINES = 48;

    /**
     * Chave de assinatura (system.license.master_key).
     *
     * @throws Exception Se a chave não estiver configurada.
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
     * Gera o conteúdo do arquivo: PADDING_LINES linhas aleatórias, uma delas com os
     * dados (JSON + HMAC-SHA256, comprimidos e em base64).
     *
     * @param array<string, mixed> $data Dados da licença (ex.: domain, expires).
     * @return string Conteúdo do arquivo.
     */
    public static function generate(array $data): string
    {
        $payload = json_encode($data);

        // Assinatura HMAC: impede alterar os dados (ex.: a data de expiração)
        $signature = hash_hmac('sha256', $payload, self::get_master_key());

        // Compacta e codifica em base64
        $realData = base64_encode(gzcompress($payload . '||' . $signature));

        $lines = [];

        for ($i = 0; $i < self::PADDING_LINES; $i++) {
            // Linhas de preenchimento aleatórias
            $lines[] = bin2hex(random_bytes(32));
        }

        // Linha com os dados assinados
        $hideAt         = min(23, self::PADDING_LINES - 1);
        $lines[$hideAt] = self::SECRET_PREFIX . $realData;

        return implode("\n", $lines);
    }

    /**
     * Lê o arquivo gerado por generate(), confere a assinatura e aplica as travas
     * de domínio e de expiração.
     *
     * @param string $filePath Caminho do arquivo.
     * @return array<string, mixed> Dados da licença.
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

        // Confere a assinatura com system.license.master_key
        $expected = hash_hmac('sha256', $payload, self::get_master_key());

        if (!hash_equals($expected, $signature)) {
            throw new Exception("MUCRM Core: Tamper detected in session meta!", 500);
        }

        $data = json_decode($payload, true);

        // Travas de domínio e de expiração
        self::run_security_checks($data);

        return $data;
    }

    /**
     * Trava de domínio (liberada em localhost/IP local) e trava de expiração.
     *
     * @param array<string, mixed> $data Dados da licença.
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

        // Trava de domínio (liberada em localhost/IP local para desenvolvimento)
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

        // Trava de expiração
        if (!empty($data['expires'])) {
            if (time() > strtotime($data['expires'])) {
                throw new Exception("MUCRM: Sua licença expirou em {$data['expires']}.", 402);
            }
        }
    }

    /**
     * Indica se o plugin está liberado (atalho para session_features::has_plugin()).
     */
    public static function has_feature(string $featureName): bool
    {
        return session_features::has_plugin($featureName);
    }
}
