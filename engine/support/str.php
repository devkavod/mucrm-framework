<?php

namespace MUCRM\engine\support;

/**
 * Text and path helpers (also available through the helpers and through
 * str('text'), which lets you chain them).
 *
 *   str::slugfy('Relatório Mensal');   // "relatorio-mensal"
 *   str::snake('ItemName');           // "item_name"
 *   str::uuid();                      // UUID v4
 */
class str
{
    /**
     * Accented letters and the plain ones that replace them. Used by slugfy() when PHP has no intl extension.
     */
    public const LATIN_ASCII = [
        'À' => 'A', 'Á' => 'A', 'Â' => 'A', 'Ã' => 'A', 'Ä' => 'A', 'Å' => 'A', 'Æ' => 'AE', 'Ç' => 'C',
        'È' => 'E', 'É' => 'E', 'Ê' => 'E', 'Ë' => 'E', 'Ì' => 'I', 'Í' => 'I', 'Î' => 'I', 'Ï' => 'I',
        'Ð' => 'D', 'Ñ' => 'N', 'Ò' => 'O', 'Ó' => 'O', 'Ô' => 'O', 'Õ' => 'O', 'Ö' => 'O', 'Ø' => 'O',
        'Ù' => 'U', 'Ú' => 'U', 'Û' => 'U', 'Ü' => 'U', 'Ý' => 'Y', 'Þ' => 'TH', 'ß' => 'ss',
        'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a', 'æ' => 'ae', 'ç' => 'c',
        'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e', 'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i',
        'ð' => 'd', 'ñ' => 'n', 'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o', 'ø' => 'o',
        'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u', 'ý' => 'y', 'þ' => 'th', 'ÿ' => 'y',
        'Œ' => 'OE', 'œ' => 'oe', 'Š' => 'S', 'š' => 's', 'Ž' => 'Z', 'ž' => 'z', 'Ÿ' => 'Y',
    ];

    /**
     * Creates a UUID, a random id that does not repeat (version 4).
     */
    public static function uuid(): string
    {
        $data = random_bytes(16);

        $data[6] = chr(ord($data[6]) & 0x0f | 0x40);

        $data[8] = chr(ord($data[8]) & 0x3f | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }

    /**
     * Tells whether the value is a UUID: 32 digits (0-9, a-f) in groups of 8-4-4-4-12. Upper and
     * lower case are accepted, because SQL Server returns it in upper case.
     *
     *   str::is_uuid('6f9619ff-8b86-d011-b42d-00c04fc964ff'); // true
     */
    public static function is_uuid(mixed $value): bool
    {
        return is_string($value)
            && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value) === 1;
    }

    /**
     * Turns text into a slug, the form used in addresses: "Relatório Mensal" → "relatorio-mensal".
     *
     * @param string $text    Original text.
     * @param string $divider What goes between the words.
     */
    public static function slugfy(string $text, string $divider = '-'): string
    {
        // Remove the accents and use lower case: "Água" -> "agua". Without the intl extension
        // (common on shared hosting), use the table above.
        $text = function_exists('transliterator_transliterate')
            ? (string) \transliterator_transliterate('Any-Latin; Latin-ASCII; Lower()', $text)
            : strtolower(strtr($text, self::LATIN_ASCII));

        // Hyphen, underscore, and the divider separate words, so they become spaces first.
        // Otherwise "galaxy-s24" would turn into "galaxys24".
        $text = str_replace(['-', '_', $divider], ' ', $text);

        // Remove what is not a letter, a digit, or a space.
        $text = preg_replace('~[^\\pL\d\s]+~u', '', $text);

        // Remove the spaces at the ends.
        $text = trim($text);

        // Put one divider in place of each group of spaces.
        $text = preg_replace('~\\s+~', $divider, $text);

        // Remove dividers left at the ends (for example "-text-").
        $text = trim($text, $divider);

        // Text with no letter or digit gives 'n-a'.
        return empty($text) ? 'n-a' : $text;
    }

    /**
     * Returns the full address of a file in the public folder.
     *
     * @param string $file Path inside the public folder (for example 'css/style.css').
     *
     * @return string Full URL for <link>, <script>, or <img> tags.
     */
    public static function asset(string $file): string
    {
        return self::src($file);
    }

    /**
     * Returns the full address of a file in the public folder:
     * src('images/logo.png') → https://site.example/images/logo.png.
     *
     * @param string $file Path inside the public folder (for example 'css/style.css').
     */
    public static function src(string $file): string
    {
        return rtrim(url_manager::get_base_url(), '/') . '/' . ltrim($file, '/');
    }

    /**
     * Returns the address of a file of the active theme (themes/{theme}/assets/...): /themes/{theme}/assets/...
     * Served by the asset_server (or the web server, after assets:publish).
     */
    public static function theme_src(?string $path = null): string
    {
        $theme = config('system.theme');

        if (!$theme) {
            throw new \Exception('MUCRM Error: Nenhum tema configurado em system.theme.');
        }

        return rtrim(url_manager::get_base_url(), '/')
            . '/themes/' . $theme . '/assets/'
            . ltrim((string) $path, '/');
    }

    /**
     * Returns the address of a file of a module (app/modules/{module}/views/assets/...):
     * /modules/{module}/assets/... Served by the asset_server (or the web server, after
     * assets:publish).
     */
    public static function plugin_src(string $plugin, ?string $path = null): string
    {
        $plugin = trim($plugin);

        if ($plugin === '' || !preg_match('/^[A-Za-z0-9_]+$/', $plugin)) {
            throw new \InvalidArgumentException('MUCRM Error: Nome de plugin inválido para plugin_src().');
        }

        return rtrim(url_manager::get_base_url(), '/')
            . '/modules/' . $plugin . '/assets/'
            . ltrim((string) $path, '/');
    }

    /**
     * Returns the full address of a file in public/assets.
     *
     * @param string $file Relative path (for example 'images/logo.png').
     */
    public static function resource(string $file): string
    {
        return rtrim(url_manager::get_base_url(), '/') . '/assets/' . ltrim($file, '/');
    }

    /**
     * Runs a method of a module handler and returns its result.
     *
     * Format: module::handler@method (all lowercase snake_case)
     * Example: plug('post::web@index') → MUCRM\modules\post\handlers\web_handler::index()
     *
     * @param string $target Target in the module::handler@method format
     * @param array $args Arguments for the method
     * @return mixed The method's result, or an empty array when it is not found
     */
    public static function plug(string $target, array $args = [])
    {
        if (!preg_match(
            '/^([a-z][a-z0-9_]*)::([a-z][a-z0-9_]*(?:\/[a-z][a-z0-9_]*)*)@([a-z][a-z0-9_]*)$/',
            $target,
            $matches
        )) {
            return [];
        }

        [, $module, $handler, $method] = $matches;

        $classes = self::plug_handler_classes($module, $handler);
        $methods = array_unique([$method, self::snake_to_camel($method)]);

        foreach ($classes as $class) {
            if (!class_exists($class)) {
                continue;
            }

            foreach ($methods as $methodName) {
                if (!method_exists($class, $methodName)) {
                    continue;
                }

                $reflection = new \ReflectionMethod($class, $methodName);

                if (!$reflection->isPublic()) {
                    return [];
                }

                if ($reflection->isStatic()) {
                    return forward_static_call_array([$class, $methodName], $args);
                }

                return call_user_func_array([new $class(), $methodName], $args);
            }
        }

        return [];
    }

    // Changing text

    /**
     * Converts to StudlyCase: "item name" / "item_name" → "ItemName".
     */
    public static function studly(string $value): string
    {
        $words = preg_split('/[\s_\-]+/u', trim($value), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return implode('', array_map(static function (string $word): string {
            return mb_strtoupper(mb_substr($word, 0, 1)) . mb_substr($word, 1);
        }, $words));
    }

    /**
     * Converts to camelCase: "item name" → "itemName".
     */
    public static function camel(string $value): string
    {
        $studly = self::studly($value);

        return mb_strtolower(mb_substr($studly, 0, 1)) . mb_substr($studly, 1);
    }

    /**
     * Converts to snake_case: "ItemName" / "item name" / "item-name" → "item_name".
     */
    public static function snake(string $value, string $delimiter = '_'): string
    {
        $value = trim($value);

        if ($value === '') {
            return '';
        }

        // Separate words written together, with capital letters: "ItemName" → "Item Name",
        // "HTMLParser" → "HTML Parser".
        $value = preg_replace('/(\p{Ll}|\d)(\p{Lu})/u', '$1 $2', $value);
        $value = preg_replace('/(\p{Lu}+)(\p{Lu}\p{Ll})/u', '$1 $2', $value);

        $words = preg_split('/[\s_\-]+/u', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return mb_strtolower(implode($delimiter, $words));
    }

    /**
     * Converts to kebab-case: "ItemName" → "item-name".
     */
    public static function kebab(string $value): string
    {
        return self::snake($value, '-');
    }

    /**
     * Cuts the text at this number of characters. A letter with an accent counts as one.
     */
    public static function limit(string $value, int $limit = 100, string $end = '...'): string
    {
        if ($limit < 0 || mb_strlen($value) <= $limit) {
            return $value;
        }

        return rtrim(mb_substr($value, 0, $limit)) . $end;
    }

    /**
     * Cuts the text at this number of words.
     */
    public static function words(string $value, int $words = 100, string $end = '...'): string
    {
        if ($words < 1) {
            return $end;
        }

        if (!preg_match('/^\s*+(?:\S++\s*+){1,' . $words . '}/u', $value, $matches)) {
            return $value;
        }

        if (mb_strlen($value) === mb_strlen($matches[0])) {
            return $value;
        }

        return rtrim($matches[0]) . $end;
    }

    /**
     * Makes a short summary: removes the HTML and extra spaces, and cuts between words.
     */
    public static function excerpt(?string $text, int $length = 160, string $end = '...'): string
    {
        $text = html_entity_decode(strip_tags((string) $text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');

        if ($length < 1 || mb_strlen($text) <= $length) {
            return $text;
        }

        $cut      = mb_substr($text, 0, $length);
        $position = mb_strrpos($cut, ' ');

        if ($position !== false && $position >= (int) ($length * 0.6)) {
            $cut = mb_substr($cut, 0, $position);
        }

        return rtrim($cut, " \t,.;:-") . $end;
    }

    /**
     * Creates a ULID: a random id with 26 letters and digits that starts with the time, so
     * sorting by it puts the oldest first.
     */
    public static function ulid(): string
    {
        $alphabet = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
        $time     = (int) floor(microtime(true) * 1000);
        $encoded  = '';

        for ($i = 0; $i < 10; $i++) {
            $encoded = $alphabet[$time % 32] . $encoded;
            $time    = intdiv($time, 32);
        }

        $bits = '';

        foreach (str_split(random_bytes(10)) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }

        foreach (str_split($bits, 5) as $chunk) {
            $encoded .= $alphabet[bindec($chunk)];
        }

        return $encoded;
    }

    /**
     * Creates random text with letters and digits, safe for passwords and tokens.
     */
    public static function random(int $length = 16): string
    {
        if ($length < 1) {
            throw new \InvalidArgumentException('random() exige tamanho maior que zero.');
        }

        $pool   = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
        $max    = strlen($pool) - 1;
        $output = '';

        for ($i = 0; $i < $length; $i++) {
            $output .= $pool[random_int(0, $max)];
        }

        return $output;
    }

    /**
     * Lists the class names plug() tries for this module and handler.
     *
     * @return list<string>
     */
    private static function plug_handler_classes(string $module, string $handler): array
    {
        if (str_contains($handler, '/')) {
            $parts     = explode('/', $handler);
            $className = array_pop($parts) . '_handler';
            $subPath   = implode('\\', $parts);

            return [
                "MUCRM\\http\\{$module}\\handlers\\{$subPath}\\{$className}",
                "MUCRM\\modules\\{$module}\\handlers\\{$subPath}\\{$className}",
            ];
        }

        return [
            "MUCRM\\http\\{$module}\\handlers\\{$handler}_handler",
            "MUCRM\\modules\\{$module}\\handlers\\{$handler}_handler",
            "MUCRM\\modules\\{$module}\\handlers\\web\\{$handler}_handler",
            "MUCRM\\modules\\{$module}\\handlers\\admin\\{$handler}_handler",
        ];
    }

    private static function snake_to_camel(string $value): string
    {
        if (!str_contains($value, '_')) {
            return $value;
        }

        return lcfirst(str_replace('_', '', ucwords($value, '_')));
    }
}
