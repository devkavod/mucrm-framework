<?php

namespace MUCRM\engine\support;

use MUCRM\engine\support\config\config;

/**
 * Consulta flags de módulos/plugins definidas em config('license').
 *
 * Sem config('license') (padrão), todos os módulos ficam liberados.
 * Definindo config('license') com 'expires' e 'plugins', a aplicação passa a
 * restringir os módulos conforme essa lista.
 *
 * Formatos de plugins:
 *  - atual:  ['finance' => true, 'rankings' => false]
 *  - mapa:   ['finance' => ['status' => true], ...]
 *  - legado: ['finance', 'rankings']
 */
class session_features
{
    /**
     * Indica se as restrições configuradas estão válidas (data em 'expires').
     * Sem config('license'), sempre true.
     */
    public static function is_active(): bool
    {
        $data = self::payload();

        // Sem restrições configuradas: framework livre, tudo ativo.
        if ($data === null) {
            return true;
        }

        return self::date_is_valid($data['expires'] ?? null);
    }

    /** Indica se o plugin está liberado. Sem config('license'), sempre true. */
    public static function has_plugin(string $plugin): bool
    {
        $plugin = trim($plugin);

        if ($plugin === '') {
            return false;
        }

        // Sem restrições configuradas: todos os módulos liberados.
        if (self::payload() === null) {
            return true;
        }

        if (!self::is_active()) {
            return false;
        }

        $status = self::plugin_status($plugin);

        return $status === true;
    }

    /**
     * Status bruto do plugin: true / false / null (inexistente).
     */
    public static function plugin(string $plugin): ?bool
    {
        return self::plugin_status(trim($plugin));
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function payload(): ?array
    {
        $data = config('license');

        if (!is_array($data) || $data === []) {
            $data = config::get('license');
        }

        return is_array($data) && $data !== [] ? $data : null;
    }

    private static function plugin_status(string $plugin): ?bool
    {
        $data = self::payload();

        if ($data === null || !array_key_exists('plugins', $data)) {
            return null;
        }

        $plugins = $data['plugins'];

        if (!is_array($plugins) || $plugins === []) {
            return null;
        }

        // Lista legada: ["finance", "rankings"]
        if (array_is_list($plugins)) {
            foreach ($plugins as $item) {
                if (is_string($item) && hash_equals($item, $plugin)) {
                    return true;
                }
            }

            return null;
        }

        if (!array_key_exists($plugin, $plugins)) {
            return null;
        }

        $entry = $plugins[$plugin];

        if (is_bool($entry)) {
            return $entry;
        }

        if (is_array($entry)) {
            return self::normalize_status($entry['status'] ?? null);
        }

        return self::normalize_status($entry);
    }

    private static function normalize_status(mixed $status): ?bool
    {
        if ($status === null) {
            return null;
        }

        if (is_bool($status)) {
            return $status;
        }

        if (is_int($status) || is_float($status)) {
            return (int) $status === 1;
        }

        if (is_string($status)) {
            $normalized = strtolower(trim($status));

            if (in_array($normalized, ['1', 'true', 'active', 'yes', 'on'], true)) {
                return true;
            }

            if (in_array($normalized, ['0', 'false', 'inactive', 'no', 'off'], true)) {
                return false;
            }
        }

        return null;
    }

    private static function date_is_valid(mixed $expires): bool
    {
        if ($expires === null || $expires === '') {
            return false;
        }

        if (!is_string($expires) && !is_numeric($expires)) {
            return false;
        }

        $expires = (string) $expires;

        if ($expires === 'lifetime') {
            return true;
        }

        // system.timezone (novo) ou system.timestamp (chave usada pelos projetos existentes).
        $tz = (string) (config('system.timezone') ?: config('system.timestamp') ?: 'America/Sao_Paulo');

        try {
            $timezone = new \DateTimeZone($tz);
        } catch (\Throwable) {
            $timezone = new \DateTimeZone('UTC');
        }

        $end = \DateTimeImmutable::createFromFormat('Y-m-d', substr($expires, 0, 10), $timezone)
            ?: new \DateTimeImmutable($expires, $timezone);

        $endOfDay = $end->setTime(23, 59, 59);
        $now      = new \DateTimeImmutable('now', $timezone);

        return $now <= $endOfDay;
    }
}
