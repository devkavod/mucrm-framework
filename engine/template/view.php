<?php

namespace MUCRM\engine\template;

/**
 * Renders .mucrm.php views, with layouts and content stacks.
 *
 *   view::render('news.index', ['news' => $news]);                  // no layout
 *   view::render('news.index', ['news' => $news], '_layouts.app');  // with a layout
 *
 * A view 'news.index' is looked up, in this order, in: the module (when the view
 * belongs to one: views/news/index.mucrm.php, then views/php/news/index.mucrm.php),
 * themes/{active theme}/news/index.mucrm.php, themes/{active theme}/php/news/index.mucrm.php,
 * the same under the default theme, themes/... (shared folders), and the engine's
 * internal views (interval/views). .mucrm.php views live at the theme root (and in
 * views/ on a module); the php/ folder is read for projects created in 2.3 through 2.5.
 *
 * The layout receives the view HTML in $content.
 */
final class view
{
    /** Folder read for compatibility (2.3 through 2.5); views live at the theme root and in views/ on a module. */
    public const PHP_FOLDER = 'php';

    private static ?string $layoutPath = null;

    /** @var array<string, mixed> */
    private static array $layoutData = [];

    /** @var array<string, list<string>> */
    private static array $stacks = ['styles' => [], 'scripts' => []];

    private static ?string $contextModule = null;

    private static int $renderDepth = 0;

    /** On when the theme error page failed: errors.* comes only from the engine. */
    private static bool $engineErrors = false;

    /**
     * Sets the layout that wraps the view.
     *
     * Called inside the view, like Blade's @extends, it wraps that view and wins
     * over the handler's layout. Variables passed here reach the layout and win
     * over the ones the view received:
     *
     *   <?php layout('errors.minimal', ['title' => 'Page not found', 'code' => 404]); ?>
     *
     * Called outside a view, it applies to the next render.
     *
     * @param string               $path Layout name (e.g. '_layouts.app').
     * @param array<string, mixed> $data Extra layout variables.
     */
    public static function layout(string $path, array $data = []): void
    {
        self::$layoutPath = self::resolve_layout($path);
        self::$layoutData = $data;
    }

    /** Appends content to a stack (e.g. 'styles', 'scripts') for the layout to print. */
    public static function push(string $stack, string $content): void
    {
        $content = trim($content);

        if ($content !== '') {
            self::$stacks[$stack][] = $content;
        }
    }

    /** Content stacked so far, one item per line. */
    public static function stack(string $name): string
    {
        return implode("\n", self::$stacks[$name] ?? []);
    }

    /** Empties the stacks (done automatically at the end of rendering). */
    public static function flush_stacks(): void
    {
        self::$stacks = ['styles' => [], 'scripts' => []];
    }

    /**
     * Renders the view and returns the HTML.
     *
     * @param string                           $view   Dotted name ('news.index') or a file path.
     * @param array<string, mixed>|string|null $data   View variables; a string is treated as $layout.
     * @param string|null                      $layout Layout that wraps the view.
     * @throws \RuntimeException When the view or the layout is not found.
     */
    public static function render(string $view, array|string|null $data = [], ?string $layout = null): string
    {
        if (is_string($data)) {
            $layout = $data;
            $data   = [];
        } elseif ($data === null) {
            $data = [];
        }

        $wrapLayout = null;
        $wrapData   = [];
        $nested     = self::$renderDepth > 0;

        if ($layout !== null) {
            $wrapLayout = self::resolve_layout($layout);
            $wrapData   = $data;
        } elseif (!$nested && self::$layoutPath !== null) {
            // layout() was called before rendering.
            $wrapLayout       = self::$layoutPath;
            $wrapData         = self::$layoutData;
            self::$layoutPath = null;
            self::$layoutData = [];
        }

        // On a view included inside another (e.g. view('_components.menu')), the layout
        // the outer view already declared stays put: it belongs to that view, not this one.
        $outerLayout      = [self::$layoutPath, self::$layoutData];
        self::$layoutPath = null;
        self::$layoutData = [];

        $previousModule = self::$contextModule;
        $viewInput      = $view;
        $viewName       = is_file($viewInput) ? $viewInput : self::prepare_view_name($viewInput);

        self::$renderDepth++;

        try {
            $viewPath = is_file($viewName) ? $viewName : self::resolve($viewName);
            extract($data, EXTR_SKIP);

            ob_start();

            include $viewPath;
            $html = (string) ob_get_clean();

            // layout() called inside this view: it wraps this view, in place of the outer layout.
            if (self::$layoutPath !== null) {
                $wrapLayout       = self::$layoutPath;
                $wrapData         = array_merge($wrapData, $data, self::$layoutData);
                self::$layoutPath = null;
                self::$layoutData = [];
            } else {
                $wrapData = array_merge($wrapData, $data);
            }

            if ($wrapLayout === null) {
                return $html;
            }

            return self::render($wrapLayout, array_merge($wrapData, [
                'content'            => $html,
                'content_for_layout' => $html,
            ]));
        } finally {
            [self::$layoutPath, self::$layoutData] = $outerLayout;
            self::$renderDepth--;

            if (self::$renderDepth === 0) {
                self::$contextModule = null;
                self::flush_stacks();
            } else {
                self::$contextModule = $previousModule;
            }
        }
    }

    /**
     * Error page, Laravel-style:
     *
     * - the errors.{code} view (404, 500...); without it, errors.4xx or errors.5xx;
     * - the theme's wins over the engine's (php mucrm publish:view errors.404, or
     *   publish:view errors to copy them all). The engine's use the errors.minimal
     *   layout: publishing just that one changes the look of all of them;
     * - if the theme's fails (e.g. its layout queries a database that is down), the engine's are used;
     * - with debug on (config/system.php), a 500 shows the engine's debug screen,
     *   with the message, the file, and the stack trace;
     * - if everything fails, a plain HTML snippet is returned.
     *
     * The view receives $code, plus $data.
     *
     * @param int                  $code HTTP code (403, 404, 405, 419, 500, 503...).
     * @param array<string, mixed> $data View variables (on 500: message, file, line, trace).
     */
    public static function render_error(int $code, array $data = []): string
    {
        $savedLayoutPath = self::$layoutPath;
        $savedLayoutData = self::$layoutData;
        $savedModule     = self::$contextModule;
        $savedDepth      = self::$renderDepth;

        self::$layoutPath    = null;
        self::$layoutData    = [];
        self::$contextModule = null;
        self::$renderDepth   = 0;

        $level = ob_get_level();
        $data  = array_merge(['code' => $code], $data);
        $debug = function_exists('config') && config('system.debug') === true;

        try {
            if ($code === 500 && $debug) {
                return self::render(self::interval_view_path('exception'), $data);
            }

            try {
                return self::render(self::error_view($code), $data);
            } catch (\Throwable) {
                // The theme view failed: try again with only the engine views.
                while (ob_get_level() > $level) {
                    ob_end_clean();
                }

                self::$layoutPath   = null;
                self::$layoutData   = [];
                self::$engineErrors = true;

                return self::render(self::error_view($code), $data);
            }
        } catch (\Throwable) {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }

            // Error details show only when debug is on.
            if (!$debug) {
                return "<h1>{$code}</h1>";
            }

            $message = htmlspecialchars((string) ($data['message'] ?? 'Erro interno'), ENT_QUOTES, 'UTF-8');
            $file    = htmlspecialchars((string) ($data['file'] ?? ''), ENT_QUOTES, 'UTF-8');
            $line    = htmlspecialchars((string) ($data['line'] ?? ''), ENT_QUOTES, 'UTF-8');

            return "<h1>{$code}</h1><p>{$message}</p><p><code>{$file}:{$line}</code></p>";
        } finally {
            self::$layoutPath    = $savedLayoutPath;
            self::$layoutData    = $savedLayoutData;
            self::$contextModule = $savedModule;
            self::$renderDepth   = $savedDepth;
            self::$engineErrors  = false;
        }
    }

    /**
     * errors.{code} when it exists (in the theme or the engine); otherwise errors.4xx or errors.5xx.
     */
    private static function error_view(int $code): string
    {
        $group = 'errors.' . intdiv($code, 100) . 'xx';

        foreach (["errors.{$code}", $group] as $view) {
            foreach (self::candidate_paths($view) as $candidate) {
                if (is_file($candidate)) {
                    return $view;
                }
            }
        }

        return "errors.{$code}";
    }

    private static function prepare_view_name(string $view): string
    {
        if (is_file($view)) {
            return $view;
        }

        $view = self::normalize_view_path($view);

        if (self::$renderDepth === 0) {
            if ($module = self::extract_module_slug($view)) {
                self::$contextModule = $module;
                $view                = self::strip_module_prefix($view, $module);
            } elseif ($module = self::module_from_including_file()) {
                self::$contextModule = $module;
            }
        }

        return $view;
    }

    private static function resolve(string $view): string
    {
        if (is_file($view)) {
            return $view;
        }

        $view = self::normalize_view_path($view);

        foreach (self::candidate_paths($view) as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        $hint = '';

        if (function_exists('config') && config('system.debug')) {
            $tried = implode(', ', self::candidate_paths($view));
            $hint  = " Tentou: {$tried}";
        }

        throw new \RuntimeException("View [{$view}] não encontrada.{$hint}");
    }

    private static function resolve_layout(string $layout): string
    {
        if (is_file($layout)) {
            return $layout;
        }

        $candidates = array_values(array_filter(array_unique([
            $layout,
            self::alternate_layout_path($layout),
            $layout === 'layout-default' ? '_layouts.app' : null,
        ])));

        foreach ($candidates as $candidate) {
            try {
                return self::resolve($candidate);
            } catch (\Throwable) {
                continue;
            }
        }

        $legacy = self::interval_view_path($layout);

        if (is_file($legacy)) {
            return $legacy;
        }

        throw new \RuntimeException("Layout [{$layout}] não encontrado.");
    }

    /**
     * Accepts layouts.app and _layouts.app (and the same under panels.admin.*).
     */
    private static function alternate_layout_path(string $layout): ?string
    {
        $layout = self::normalize_view_path($layout);

        if (preg_match('/(^|\.)_layouts(\.|$)/', $layout) === 1) {
            $legacy = preg_replace('/(^|\.)_layouts(\.|$)/', '$1layouts$2', $layout, 1);

            return is_string($legacy) && $legacy !== $layout ? $legacy : null;
        }

        if (preg_match('/(^|\.)layouts(\.|$)/', $layout) === 1) {
            $current = preg_replace('/(^|\.)layouts(\.|$)/', '$1_layouts$2', $layout, 1);

            return is_string($current) && $current !== $layout ? $current : null;
        }

        return null;
    }

    /** @return list<string> */
    private static function candidate_paths(string $view): array
    {
        $paths = [];

        $push = static function (?string $path) use (&$paths): void {
            if ($path !== null && $path !== '') {
                $paths[] = $path;
            }
        };

        // The theme error page failed (render_error): errors.* from the engine only, layout included.
        if (self::$engineErrors && preg_match('#^errors[./]#', $view) === 1) {
            return [self::interval_view_path($view)];
        }

        // Explicit module prefix: hall_fame.compact, shop.admin.index
        if ($slug = self::extract_module_slug($view)) {
            $relative = self::strip_module_prefix($view, $slug);
            self::push_module_view_candidates($push, $slug, $relative);
        }

        if (self::$contextModule !== null && !self::view_has_module_prefix($view)) {
            self::push_module_view_candidates($push, self::$contextModule, $view);
        }

        // Shared folders at the themes/ root (mails, panels, gates, …).
        // They do not live under themes/{theme}/.
        if (self::is_shared_theme_view($view)) {
            $push(self::shared_theme_path($view));
            $push(self::interval_view_path($view));

            return array_values(array_unique($paths));
        }

        // The theme root and, for compatibility (2.3 through 2.5), themes/{theme}/php/.
        foreach (self::theme_candidates() as $theme) {
            $push(self::theme_view_path($theme, $view));
            $push(self::theme_view_path($theme, self::PHP_FOLDER . '.' . $view));
        }

        $push(self::shared_theme_path($view));

        // Engine internal views (pagination, errors, layout-default, …)
        $push(self::interval_view_path($view));

        if ($slug = self::module_from_including_file()) {
            self::push_module_view_candidates($push, $slug, $view);
        }

        return array_values(array_unique($paths));
    }

    /**
     * Shared folder at the themes/ root (mails, panels, gates, …).
     * Any directory under themes/{name}/ that is not the active theme from config.
     */
    private static function is_shared_theme_view(string $view): bool
    {
        if (!str_contains($view, '.')) {
            return false;
        }

        $first = strtolower(explode('.', $view, 2)[0] ?? '');

        if ($first === '' || !preg_match('/^[a-z][a-z0-9_]*$/', $first)) {
            return false;
        }

        // The active theme (system.theme) does not count as a shared folder
        foreach (self::theme_candidates() as $theme) {
            if (strtolower($theme) === $first) {
                return false;
            }
        }

        return is_dir(self::project_path('themes/' . $first));
    }

    /**
     * @param callable(?string): void $push       Appends a candidate path.
     * @param string                  $moduleSlug Module.
     * @param string                  $relative   View path relative to the module.
     */
    private static function push_module_view_candidates(callable $push, string $moduleSlug, string $relative): void
    {
        // The module view in the theme wins: themes/{theme}/modules/{module}/ and, for
        // compatibility (2.3 through 2.5), themes/{theme}/php/modules/{module}/.
        foreach (self::theme_candidates() as $theme) {
            foreach (['modules', self::PHP_FOLDER . '/modules'] as $folder) {
                if (self::theme_has_modules_override($theme, $folder)) {
                    $push(self::theme_module_path($theme, $folder, $moduleSlug, $relative));
                }
            }
        }

        // Otherwise the module's own: app/modules/{module}/views/ and, for compatibility, views/php/.
        $push(self::module_view_path($moduleSlug, $relative));
        $push(self::module_view_path($moduleSlug, self::PHP_FOLDER . '.' . $relative));
    }

    private static function normalize_view_path(string $view): string
    {
        $view = str_replace('\\', '/', trim($view));

        if (str_ends_with($view, '.mucrm.php')) {
            $view = substr($view, 0, -10);
        }

        return $view;
    }

    private static function view_has_module_prefix(string $view): bool
    {
        return self::extract_module_slug($view) !== null;
    }

    private static function extract_module_slug(string $view): ?string
    {
        if (!str_contains($view, '.')) {
            return null;
        }

        $first = explode('.', $view, 2)[0];

        if (!preg_match('/^[a-z][a-z0-9_]*$/i', $first)) {
            return null;
        }

        $slug = strtolower($first);

        return self::module_views_dir($slug) !== null ? $slug : null;
    }

    private static function strip_module_prefix(string $view, string $moduleSlug): string
    {
        $slug   = strtolower($moduleSlug);
        $prefix = $slug . '.';

        if (str_starts_with($view, $prefix)) {
            return substr($view, strlen($prefix));
        }

        $first       = explode('.', $view, 2)[0];
        $firstPrefix = $first . '.';

        if (str_starts_with($view, $firstPrefix)
            && strtolower($first) === strtolower($slug)) {
            return substr($view, strlen($firstPrefix));
        }

        return $view;
    }

    private static function module_from_including_file(): ?string
    {
        $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 12);

        foreach ($trace as $frame) {
            $file = $frame['file'] ?? '';

            if ($file === '' || str_contains($file, 'view.php')) {
                continue;
            }

            if (preg_match('#/app/modules/([^/]+)/views/#i', str_replace('\\', '/', $file), $m)) {
                return strtolower($m[1]);
            }
        }

        return null;
    }

    private static function module_views_dir(string $moduleSlug): ?string
    {
        $slug = strtolower($moduleSlug);
        $path = app_path("modules/{$slug}/views");

        return is_dir($path) ? $path : null;
    }

    private static function module_view_path(string $moduleSlug, string $relative): ?string
    {
        $viewsDir = self::module_views_dir($moduleSlug);

        if ($viewsDir === null) {
            return null;
        }

        return $viewsDir . '/' . str_replace('.', '/', $relative) . '.mucrm.php';
    }

    private static function theme_view_path(string $theme, string $view): string
    {
        return self::project_path('themes/' . $theme . '/' . str_replace('.', '/', $view) . '.mucrm.php');
    }

    /**
     * Views outside the active theme: themes/panels/..., themes/gates/..., themes/mails/...
     */
    private static function shared_theme_path(string $view): string
    {
        return self::project_path('themes/' . str_replace('.', '/', $view) . '.mucrm.php');
    }

    /**
     * Internal views: {engine}/interval/views/pagination/default.mucrm.php, and so on.
     *
     * Resolved from the engine itself, which may live in app/engine (a folder)
     * or in vendor/ (a Composer package).
     */
    private static function interval_view_path(string $view): string
    {
        return str_replace('\\', '/', dirname(__DIR__))
            . '/interval/views/' . str_replace('.', '/', $view) . '.mucrm.php';
    }

    private static function theme_module_path(string $theme, string $folder, string $moduleSlug, string $relative): string
    {
        $slug = strtolower($moduleSlug);

        return self::project_path(
            'themes/' . $theme . '/' . $folder . '/' . $slug . '/'
            . str_replace('.', '/', $relative) . '.mucrm.php'
        );
    }

    private static function theme_has_modules_override(string $theme, string $folder): bool
    {
        return is_dir(self::project_path('themes/' . $theme . '/' . $folder));
    }

    /**
     * Absolute path at the project root (themes/, storage/, …).
     * Preference: base_path → MUCRM_ROOT → dirname(MUCRM_APP_PATH).
     */
    private static function project_path(string $relative): string
    {
        $relative = ltrim(str_replace('\\', '/', $relative), '/');
        $base     = rtrim(str_replace('\\', '/', (string) base_path()), '/');

        if ($base === '' && defined('MUCRM_ROOT') && MUCRM_ROOT !== '') {
            $base = rtrim(str_replace('\\', '/', (string) MUCRM_ROOT), '/');
        }

        if ($base === '' && defined('MUCRM_APP_PATH') && MUCRM_APP_PATH !== '') {
            $base = rtrim(str_replace('\\', '/', dirname((string) MUCRM_APP_PATH)), '/');
        }

        return $base === '' ? $relative : $base . '/' . $relative;
    }

    /**
     * Active public theme and, when it is a different one, default as the fallback.
     * The same order used to resolve .mucrm.php views.
     *
     * @return list<string>
     */
    public static function theme_stack(): array
    {
        return self::theme_candidates();
    }

    /** @return list<string> */
    private static function theme_candidates(): array
    {
        $active = (string) (function_exists('config') ? config('system.theme') : 'default');

        if ($active === '') {
            $active = 'default';
        }

        return $active === 'default' ? ['default'] : [$active, 'default'];
    }
}
