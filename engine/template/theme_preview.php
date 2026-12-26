<?php

/**
 * Part of the MUCRM Framework, distributed under the MIT license.
 * Questions: https://mucrm.com.br/docs
 */

namespace MUCRM\engine\template;

use MUCRM\engine\support\{session, url_manager};

/**
 * Theme preview without activating it: signed-in admins only.
 *
 *   ?theme=muvoke     view the site with the "muvoke" theme (stored in the session)
 *   ?theme=off        back to the active theme (also: ?theme= or ?theme=<active theme>)
 *
 * The real theme is kept in config('system.theme_live'), and config('system.theme') becomes the
 * previewed one for this session only. Other visitors still see the real theme.
 * A fixed bar at the bottom says this is a preview and offers a way out.
 */
final class theme_preview
{
    public const SESSION_KEY = 'theme_preview';

    private static ?string $previewing = null;

    /**
     * Applies the session's theme preview (signed-in admin, and not the CLI).
     * Called by kernel::boot() after the engine starts.
     */
    public static function apply(): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }

        $live = (string) config('system.theme', '');
        self::set('system.theme_live', $live);

        if (!session::has('admin_session')) {
            return;
        }

        if (array_key_exists('theme', $_GET) && is_string($_GET['theme'])) {
            $requested = trim($_GET['theme']);

            if ($requested === '' || strcasecmp($requested, 'off') === 0 || strcasecmp($requested, $live) === 0) {
                session::forget(self::SESSION_KEY);
            } elseif (self::is_theme($requested)) {
                session::set(self::SESSION_KEY, $requested);
            }
        }

        $preview = session::get(self::SESSION_KEY);

        if (!is_string($preview) || $preview === '' || !self::is_theme($preview)) {
            session::forget(self::SESSION_KEY);

            return;
        }

        self::$previewing = $preview;
        self::set('system.theme', $preview);

        if (!self::is_panel_request()) {
            ob_start([self::class, 'inject_bar']);
        }
    }

    /** Writes the value in the two places that keep the config (support\config and core\config). */
    private static function set(string $key, mixed $value): void
    {
        \MUCRM\engine\support\config\config::set($key, $value);
        \MUCRM\engine\core\config::set($key, $value);
    }

    /** Theme being previewed on this request (null = the active theme). */
    public static function current(): ?string
    {
        return self::$previewing;
    }

    /**
     * Every folder under themes/ is a theme, unless it is turned off in
     * config('system.themes'): ['my-folder' => 'off'] (also accepts false, 0, 'no').
     */
    public static function is_theme(string $slug): bool
    {
        if (!self::valid_name($slug) || in_array(strtolower($slug), self::disabled(), true)) {
            return false;
        }

        $dir = rtrim(str_replace('\\', '/', (string) (defined('MUCRM_BASE_PATH') ? MUCRM_BASE_PATH : '')), '/') . '/themes/' . $slug;

        return is_dir($dir) && !is_link($dir);
    }

    /** Folder name accepted as a theme (no leading dot, no path). */
    public static function valid_name(string $slug): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/', $slug);
    }

    /**
     * Folders turned off in config('system.themes'), lowercased.
     *
     * @param array<string, mixed>|null $map default: config('system.themes')
     * @return list<string>
     */
    public static function disabled(?array $map = null): array
    {
        $map ??= (array) config('system.themes', ['gates' => 'off', 'mails' => 'off', 'panels' => 'off']);
        $off = [];

        foreach ($map as $folder => $state) {
            if (is_string($folder) && self::is_off($state)) {
                $off[] = strtolower($folder);
            }
        }

        return $off;
    }

    private static function is_off(mixed $state): bool
    {
        if (is_bool($state)) {
            return !$state;
        }

        return in_array(strtolower(trim((string) $state)), ['off', 'false', '0', 'no', 'nao', 'não', 'disabled'], true);
    }

    /** The panel and the editor do not get the bar (they have their own layout). */
    private static function is_panel_request(): bool
    {
        $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);

        return (bool) preg_match('#/(admin|subadmin|studio)(/|$)#i', $path);
    }

    /** Inserts the preview bar before </body> on HTML responses. */
    public static function inject_bar(string $html): string
    {
        foreach (\MUCRM\engine\http\headers::all() as $header) {
            if (stripos($header, 'content-type:') === 0 && stripos($header, 'text/html') === false) {
                return $html;
            }
        }

        $position = strripos($html, '</body>');

        if ($position === false || self::$previewing === null) {
            return $html;
        }

        $base   = rtrim(url_manager::get_base_url(), '/');
        $path   = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        $query  = $_GET;
        $query['theme'] = 'off';
        $exit   = $path . '?' . http_build_query($query);
        $themes = $base . '/admin/config/themes';
        $name   = htmlspecialchars(self::$previewing, ENT_QUOTES, 'UTF-8');
        $live   = htmlspecialchars((string) config('system.theme_live', ''), ENT_QUOTES, 'UTF-8');

        $bar = '<div id="mucrm-theme-preview" style="position:fixed;left:50%;bottom:16px;transform:translateX(-50%);z-index:2147483000;'
            . 'display:flex;align-items:center;gap:12px;padding:8px 8px 8px 14px;border-radius:999px;background:rgba(10,10,10,.92);'
            . 'border:1px solid #2a2a2a;box-shadow:0 10px 30px rgba(0,0,0,.45);color:#fafafa;font:500 13px/1.2 system-ui,-apple-system,Segoe UI,sans-serif;'
            . 'backdrop-filter:blur(6px);max-width:calc(100vw - 24px)">'
            . '<span style="width:8px;height:8px;border-radius:50%;background:#f59e0b;flex:none"></span>'
            . '<span style="white-space:nowrap;overflow:hidden;text-overflow:ellipsis">Prévia do tema <strong>' . $name . '</strong>'
            . '<span style="color:#a1a1a1"> · só você vê · ativo: ' . $live . '</span></span>'
            . '<a href="' . htmlspecialchars($themes, ENT_QUOTES, 'UTF-8') . '" style="color:#fafafa;text-decoration:none;padding:6px 10px;border-radius:999px;border:1px solid #333;white-space:nowrap">Temas</a>'
            . '<a href="' . htmlspecialchars($exit, ENT_QUOTES, 'UTF-8') . '" style="color:#0a0a0a;background:#fafafa;text-decoration:none;padding:6px 12px;border-radius:999px;font-weight:600;white-space:nowrap">Sair da prévia</a>'
            . '</div>';

        return substr($html, 0, $position) . $bar . substr($html, $position);
    }
}
