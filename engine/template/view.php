<?php

namespace MUCRM\engine\template;

/**
 * Produces the HTML of .mucrm.php views, with layouts and lists of styles and scripts (stacks).
 *
 *   view::render('news.index', ['news' => $news]);                  // no layout
 *   view::render('news.index', ['news' => $news], '_layouts.app');  // with a layout
 *
 * A view 'news.index' is looked up, in this order, in: the module (when the view
 * belongs to one: views/news/index.mucrm.php, then views/php/news/index.mucrm.php),
 * themes/{active theme}/news/index.mucrm.php, themes/{active theme}/php/news/index.mucrm.php,
 * the same under the default theme, themes/... (shared folders), and the views that come with
 * the framework (interval/views). .mucrm.php views live at the theme root (and in
 * views/ on a module); a php/ folder is also read.
 *
 * The layout receives the view HTML in $content.
 */
final class view
{
    /** A folder that is also read; views normally live at the theme root and in views/ on a module. */
    public const PHP_FOLDER = 'php';

    private static ?string $layoutPath = null;

    /** @var array<string, mixed> */
    private static array $layoutData = [];

    /** @var array<string, list<string>> */
    private static array $stacks = ['styles' => [], 'scripts' => []];

    private static ?string $contextModule = null;

    private static int $renderDepth = 0;

    /** true after the theme's error page failed: from then on, only the framework's error pages are used. */
    private static bool $engineErrors = false;

    /**
     * Sets the layout that wraps the view.
     *
     * Called inside the view, it is the layout of that view, even if the handler chose another one.
     * The variables passed here go to the layout and replace the ones with the same name that the
     * view received:
     *
     *   <?php layout('errors.minimal', ['title' => 'Page not found', 'code' => 404]); ?>
     *
     * Called outside a view, it is used by the next view.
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

    /** Everything added to the stack so far, one item per line. */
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

        // A view printed inside another (e.g. view('_components.menu')) does not change the layout
        // that the outer view already chose.
        $outerLayout      = [self::$layoutPath, self::$layoutData];
        self::$layoutPath = null;
        self::$layoutData = [];

        $previousModule = self::$contextModule;
        $viewInput      = $view;
        $viewName       = is_file($viewInput) ? $viewInput : self::prepare_view_name($viewInput);

        self::$renderDepth++;
        $level = ob_get_level();

        try {
            $viewPath = is_file($viewName) ? $viewName : self::resolve($viewName);

            ob_start();
            self::include_view($viewPath, $data);

            // If the view opened an output buffer and forgot to close it, its content goes to the page.
            while (ob_get_level() > $level + 1) {
                ob_end_flush();
            }

            $html = (string) ob_get_clean();

            // layout() was called inside this view: use that layout.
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
            // The view failed halfway: discard what it printed, so it does not appear in the next response.
            while (ob_get_level() > $level) {
                ob_end_clean();
            }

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
     * Runs the view file with only its own variables, plus $data with all of them (unless
     * one of them is already called 'data').
     *
     * @param array<string, mixed> $__data
     */
    private static function include_view(string $__path, array $__data): void
    {
        // EXTR_SKIP: data with a variable called '__path' cannot change the file that is included.
        extract($__data, EXTR_SKIP);

        if (!array_key_exists('data', $__data)) {
            $data = $__data;
        }

        include $__path;
    }

    /**
     * HTML of the error page, chosen in this order:
     *
     * - the errors.{code} view (404, 500...); without it, errors.4xx or errors.5xx;
     * - the theme's page is used before the framework's (php mucrm publish:view errors.404, or
     *   publish:view errors to copy them all). The framework's pages use the errors.minimal
     *   layout: copying only that one changes the look of all of them;
     * - if the theme's page fails (e.g. it needs a database that is down), the framework's is used;
     * - with debug on (config/system.php), a 500 shows the engine's debug screen,
     *   with the message, the file, and the list of calls that led to the error;
     * - if everything fails, a simple HTML text is returned.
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
                // The theme's page failed: try again only with the framework's pages.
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
            // Only the name: 'dashboard' is themes/{theme}/_layouts/dashboard.mucrm.php, even when the
            // theme also has a page called dashboard.
            preg_match('/^[A-Za-z0-9_-]+$/', $layout) === 1 ? '_layouts.' . $layout : null,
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
     * Another place to look for the layout: with '_' or without it (layouts.app and _layouts.app,
     * and the same under panels.admin.*).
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

        // The theme's error page failed (render_error): use only the framework's errors.* and layout.
        if (self::$engineErrors && preg_match('#^errors[./]#', $view) === 1) {
            return [self::interval_view_path($view)];
        }

        // The name starts with a module: hall_fame.compact, shop.admin.index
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

        // The theme root, and also themes/{theme}/php/.
        foreach (self::theme_candidates() as $theme) {
            $push(self::theme_view_path($theme, $view));
            $push(self::theme_view_path($theme, self::PHP_FOLDER . '.' . $view));
        }

        $push(self::shared_theme_path($view));

        // Views that come with the framework (pagination, errors, layout-default, …)
        $push(self::interval_view_path($view));

        if ($slug = self::module_from_including_file()) {
            self::push_module_view_candidates($push, $slug, $view);
        }

        return array_values(array_unique($paths));
    }

    /**
     * Is it in a shared folder of themes/ (mails, panels, gates, …)? That is any folder of themes/
     * that is not the theme in use.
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

        // The theme in use (system.theme) is not a shared folder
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
        // The theme's version of a module view comes first: themes/{theme}/modules/{module}/, and also
        // themes/{theme}/php/modules/{module}/.
        foreach (self::theme_candidates() as $theme) {
            foreach (['modules', self::PHP_FOLDER . '/modules'] as $folder) {
                if (self::theme_has_modules_override($theme, $folder)) {
                    $push(self::theme_module_path($theme, $folder, $moduleSlug, $relative));
                }
            }
        }

        // Then the module's own view: app/modules/{module}/views/, and also views/php/.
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
     * The path starts from this file, because the framework may be in app/engine (a folder)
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
     * The root comes from base_path; without it, from MUCRM_ROOT, and then from MUCRM_APP_PATH.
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
     * Theme in use and, after it, the default theme, where a missing view is looked for.
     * .mucrm.php views are searched in this same order.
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
        // The config class and not the config() function: publish:stack and the make: commands run
        // without starting the framework, when the function does not exist yet.
        $active = (string) \MUCRM\engine\core\config::get('system.theme');

        if ($active === '') {
            $active = 'default';
        }

        return $active === 'default' ? ['default'] : [$active, 'default'];
    }
}
