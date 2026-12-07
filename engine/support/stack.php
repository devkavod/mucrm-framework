<?php

namespace MUCRM\engine\support;

use MUCRM\engine\core\kernel;
use MUCRM\engine\template\view;

/**
 * Stack de views do projeto: php (padrão), vue ou react.
 *
 * Definida em config/system.php ('stack' => 'php'). Sem a chave — projetos anteriores
 * à 2.3 —, a stack é deduzida da entrada JavaScript do tema ativo (vue/app.js →
 * vue, react/app.jsx → react) e, sem entrada, é php.
 */
final class stack
{
    public const PHP = 'php';

    public const VUE = 'vue';

    public const REACT = 'react';

    public const ALL = [self::PHP, self::VUE, self::REACT];

    /** Entradas JavaScript de cada stack, na ordem procurada no tema. */
    public const ENTRIES = [
        self::VUE   => ['vue/app.js', 'vue/app.ts'],
        self::REACT => ['react/app.jsx', 'react/app.tsx', 'react/app.js'],
    ];

    /** Stack configurada (system.stack) ou deduzida do tema. */
    public static function current(): string
    {
        $configured = self::configured();

        if ($configured !== null) {
            return $configured;
        }

        $entry = self::entry_in(view::theme_stack());

        return $entry !== null ? $entry[0] : self::PHP;
    }

    /**
     * Valor de system.stack, ou null quando a chave não existe.
     *
     * @throws \InvalidArgumentException Valor fora de php, vue e react.
     */
    public static function configured(): ?string
    {
        $value = function_exists('config') ? config('system.stack') : null;

        if ($value === null || $value === '') {
            return null;
        }

        $value = strtolower(trim((string) $value));

        if (!in_array($value, self::ALL, true)) {
            throw new \InvalidArgumentException(
                "Stack inválida em config/system.php: [{$value}]. Use php, vue ou react."
            );
        }

        return $value;
    }

    /** O projeto usa TypeScript na stack (entrada app.ts / app.tsx no tema). */
    public static function typescript(string $stack, ?string $theme = null): bool
    {
        $entry = self::entry_in($theme !== null ? [$theme] : view::theme_stack(), $stack);

        return $entry !== null && preg_match('/\.tsx?$/', $entry[1]) === 1;
    }

    /** Extensão dos arquivos de view da stack (.mucrm.php, .vue, .jsx ou .tsx). */
    public static function extension(string $stack, bool $typescript = false): string
    {
        return match ($stack) {
            self::VUE   => '.vue',
            self::REACT => $typescript ? '.tsx' : '.jsx',
            default     => '.mucrm.php',
        };
    }

    /**
     * Primeira entrada JavaScript existente nos temas informados.
     *
     * @param list<string> $themes
     * @return array{0: string, 1: string}|null [stack, caminho relativo à raiz]
     */
    public static function entry_in(array $themes, ?string $only = null): ?array
    {
        foreach ($themes as $theme) {
            foreach (self::ENTRIES as $stack => $entries) {
                if ($only !== null && $only !== $stack) {
                    continue;
                }

                foreach ($entries as $entry) {
                    $relative = 'themes/' . $theme . '/' . $entry;

                    if (is_file(kernel::base_path($relative))) {
                        return [$stack, $relative];
                    }
                }
            }
        }

        return null;
    }
}
