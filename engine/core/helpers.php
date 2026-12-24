<?php

use MUCRM\engine\cache\{cache_manager, store as mucrm_cache_store};
use MUCRM\engine\core\{config as mucrm_config, container as mucrm_container, kernel as mucrm_kernel};
use MUCRM\engine\eloquent\relations\collection;
use MUCRM\engine\http\web\{request as mucrm_request, response as mucrm_response};
use MUCRM\engine\support\auth\auth as mucrm_auth;
use MUCRM\engine\support\{crypt as mucrm_crypt, hash as mucrm_hash, log as mucrm_log, optional as mucrm_optional, request, request_context as mucrm_request_context, responder, session, str, stringable, to_url, translator as mucrm_translator, url_manager, validator as mucrm_validator};
use MUCRM\engine\date_time\time as mucrm_time;
use MUCRM\engine\template\view as mucrm_view;

if (!function_exists('base_url')) {
    /** Absolute URL on the site: base_url('shop') → https://site.com/shop. */
    function base_url(string $path = ''): string
    {
        $base = rtrim(url_manager::get_base_url(), '/');
        $path = ltrim(str_replace('\\', '/', $path), '/');

        return $path === '' ? $base . '/' : $base . '/' . $path;
    }
}

if (!function_exists('base_path')) {
    /** Absolute path inside the project root: base_path('storage/logs'). */
    function base_path(string $path = ''): string
    {
        return mucrm_kernel::base_path($path);
    }
}

if (!function_exists('app_path')) {
    /** Absolute path inside app/. */
    function app_path(string $path = ''): string
    {
        return base_path('app/' . ltrim(str_replace('\\', '/', $path), '/'));
    }
}

if (!function_exists('public_path')) {
    /** Absolute path inside public/. */
    function public_path(string $path = ''): string
    {
        $basePath = base_path('public');

        return $basePath . ($path ? DIRECTORY_SEPARATOR . ltrim(str_replace(['\\'], '/', $path), '/') : '');
    }
}

if (!function_exists('safe_public_path')) {
    /**
     * Absolute path inside public/, checked against absolute paths and '..'.
     *
     * @param string $path        Path relative to public.
     * @param bool   $asDirectory Whether the path is a directory (false: it is a file).
     * @param bool   $createDir   Create the directory (or the file's directory) if it is missing.
     * @throws InvalidArgumentException If the path is invalid or escapes public/.
     */
    function safe_public_path(string $path, bool $asDirectory = true, bool $createDir = false): string
    {
        if ($path === '' || str_contains($path, "\0")) {
            throw new InvalidArgumentException('Caminho público inválido.');
        }

        $normalized = str_replace('\\', '/', $path);

        if (str_starts_with($normalized, '/') || preg_match('#^[a-zA-Z]:/#', $normalized)) {
            throw new InvalidArgumentException('Caminho absoluto não permitido em public/.');
        }

        $parts = [];

        foreach (explode('/', $normalized) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                throw new InvalidArgumentException('Path traversal bloqueado.');
            }

            $parts[] = $segment;
        }

        $base     = base_path('public');
        $realBase = realpath($base);

        if ($realBase === false) {
            throw new InvalidArgumentException('Diretório public/ indisponível.');
        }

        $candidate = $realBase . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $parts);

        if ($asDirectory) {
            if (!is_dir($candidate)) {
                if (!$createDir) {
                    throw new InvalidArgumentException('Diretório de destino inexistente.');
                }

                if (!mkdir($candidate, 0755, true) && !is_dir($candidate)) {
                    throw new InvalidArgumentException('Falha ao criar diretório em public/.');
                }
            }

            $resolved = realpath($candidate);

            if ($resolved === false || ($resolved !== $realBase && !str_starts_with($resolved, $realBase . DIRECTORY_SEPARATOR))) {
                throw new InvalidArgumentException('Destino fora de public/.');
            }

            return $resolved;
        }

        $parent = dirname($candidate);
        $file   = basename($candidate);

        if (!is_dir($parent)) {
            if (!$createDir) {
                throw new InvalidArgumentException('Diretório pai inexistente.');
            }

            if (!mkdir($parent, 0755, true) && !is_dir($parent)) {
                throw new InvalidArgumentException('Falha ao criar diretório pai em public/.');
            }
        }

        $realParent = realpath($parent);

        if ($realParent === false || ($realParent !== $realBase && !str_starts_with($realParent, $realBase . DIRECTORY_SEPARATOR))) {
            throw new InvalidArgumentException('Destino fora de public/.');
        }

        return $realParent . DIRECTORY_SEPARATOR . $file;
    }
}

if (!function_exists('mucrm_class_from_file')) {
    /**
     * Fully qualified class name declared in the file (namespace + class), read
     * without including the file.
     *
     * @return string|null null when the file has no namespace and class.
     */
    function mucrm_class_from_file(string $file): ?string
    {
        $code = file_get_contents($file);

        if (
            $code === false
            || !preg_match('/^\s*namespace\s+([^;]+);/m', $code, $ns)
            || !preg_match('/^\s*(?:abstract\s+|final\s+)?(?:class|trait|interface)\s+(\w+)/m', $code, $decl)
        ) {
            return null;
        }

        return trim($ns[1]) . '\\' . trim($decl[1]);
    }
}

// Configuration

if (!function_exists('config')) {
    /**
     * Reads a setting by dot notation: config('system.environment').
     * With no key, returns every setting.
     */
    function config(?string $key = null, mixed $default = null): mixed
    {
        return mucrm_config::get($key, $default);
    }
}

// Request and response

if (!function_exists('request')) {
    /**
     * Current request (support\request). With a key, returns the submitted field.
     *
     *   request('email');
     *   request()->validate([...]);
     */
    function request(?string $key = null, mixed $default = null)
    {
        $instance = request::current();

        if ($key !== null) {
            return $instance->input($key, $default);
        }

        return $instance;
    }
}

if (!function_exists('req')) {
    /** Alias of request(). */
    function req(?string $key = null, mixed $default = null)
    {
        return request($key, $default);
    }
}

if (!function_exists('res')) {
    /** Fresh responder for building a response: res()->to('/'), res()->json([...]). */
    function res(): responder
    {
        return new responder();
    }
}

if (!function_exists('json')) {
    /**
     * Sends JSON and ends the request.
     *
     * @param array<string, mixed> $data   Response data.
     * @param int                  $status HTTP status.
     */
    function json(array $data, int $status = 200): never
    {
        request()->json($data, $status);
    }
}

// Authentication

if (!function_exists('logged')) {
    /** Whether a user is logged in on the guard. */
    function logged(string $guard = 'user'): bool
    {
        return mucrm_auth::check($guard);
    }
}

if (!function_exists('account')) {
    /** Logged-in user on the guard, or null. */
    function account(string $guard = 'user'): ?object
    {
        return mucrm_auth::user($guard);
    }
}

if (!function_exists('auth')) {
    /**
     * Logged-in user on the guard, or null.
     *
     *   auth()?->name;
     *   auth('admin');
     *
     * @return \MUCRM\shared\models\user|null
     */
    function auth(string $guard = 'user'): ?object
    {
        return mucrm_auth::user($guard);
    }
}

if (!function_exists('auth_check')) {
    /** Whether a user is logged in on the guard (same as logged()). */
    function auth_check(string $guard = 'user'): bool
    {
        return mucrm_auth::check($guard);
    }
}

if (!function_exists('storage_url')) {
    /**
     * Public URL of a storage file (path saved in the database). null/'' returns ''.
     *
     *   <img src="<?= storage_url($product->image) ?>">
     */
    function storage_url(?string $path, ?string $disk = null): string
    {
        return \MUCRM\engine\support\storage::url($path, $disk);
    }
}

if (!function_exists('can')) {
    /**
     * Does the logged-in user have this permission? Permissions live in app/permissions.php.
     *
     *   can('admin.access');
     *   can('product.edit', $product);
     */
    function can(string $ability, mixed ...$arguments): bool
    {
        return \MUCRM\engine\auth\permissions::allows($ability, ...$arguments);
    }
}

if (!function_exists('cannot')) {
    /**
     * The opposite of can().
     *
     *   if (cannot('product.delete', $product)) abort(403);
     */
    function cannot(string $ability, mixed ...$arguments): bool
    {
        return !\MUCRM\engine\auth\permissions::allows($ability, ...$arguments);
    }
}

// Validation and escaping

if (!function_exists('e')) {
    /** Escapes a value for HTML (null becomes ''). */
    function e(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('error')) {
    /** First validation error for the field (or the first of all, with no field). */
    function error(?string $field = null): string
    {
        return mucrm_validator::get_first_error($field) ?? '';
    }
}

if (!function_exists('validation_errors')) {
    /** @return array<string, string> */
    function validation_errors(): array
    {
        return mucrm_validator::get_errors();
    }
}

if (!function_exists('old')) {
    /** Previously submitted value for the field, to refill the form after an error. */
    function old(string $field, mixed $default = ''): mixed
    {
        return $_SESSION['__old_post'][$field] ?? $default;
    }
}

if (!function_exists('flash_message')) {
    /**
     * Flash message from the session (success/error/warning), or null.
     *
     * @return array{type: string, message: string}|null
     */
    function flash_message(): ?array
    {
        return request::get_flash_message();
    }
}

if (!function_exists('flash')) {
    /**
     * Reads and consumes a generic flash value (request::with / session::flash).
     */
    function flash(string $key, mixed $default = null): mixed
    {
        $value = session::flash($key);

        return $value !== null ? $value : $default;
    }
}

// Session and CSRF

if (!function_exists('session')) {
    /**
     * With a key: the session value. Without one: an object with get, set, has, forget,
     * token, regenerate, and destroy (shortcuts for support\session).
     */
    function session(?string $key = null, mixed $default = null): mixed
    {
        if ($key !== null) {
            return session::get($key, $default);
        }

        // Shortcuts for support\session
        return new class() {
            public function get(string $key, ?string $default = null)
            {
                return session::get($key, $default);
            }

            public function set(string $key, mixed $value): void
            {
                session::set($key, $value);
            }

            public function has(string $key): bool
            {
                return session::has($key);
            }

            public function forget(string $key): void
            {
                session::forget($key);
            }

            public function token(): string
            {
                return session::token();
            }

            public function regenerate(): void
            {
                session::regenerate();
            }

            public function destroy(): void
            {
                session::destroy();
            }
        };
    }
}

if (!function_exists('csrf_token')) {
    /** CSRF token from the session. */
    function csrf_token(): string
    {
        return session::token();
    }
}

if (!function_exists('csrf')) {
    /** Hidden _token field for forms. */
    function csrf(): string
    {
        return '<input type="hidden" name="_token" value="' . e(csrf_token()) . '">';
    }
}

if (!function_exists('method')) {
    /** Hidden _method field, to send PUT, PATCH, or DELETE from a form. */
    function method(string $verb): string
    {
        return '<input type="hidden" name="_method" value="' . e(strtoupper($verb)) . '">';
    }
}

// Views

if (!function_exists('layout')) {
    /**
     * Sets the layout of the current view (call it inside the view, like Blade's @extends).
     * Variables passed here reach the layout.
     *
     *   <?php layout('_layouts.app', ['menu' => 'blog']); ?>
     *
     * @param string               $name Layout name (for example '_layouts.app').
     * @param array<string, mixed> $data Extra variables for the layout.
     */
    function layout(string $name, array $data = []): void
    {
        mucrm_view::layout($name, $data);
    }
}

if (!function_exists('view')) {
    /**
     * Renders a view.
     *
     * Examples:
     *   view('invoice')
     *   view('invoice', '_layouts.app')
     *   view('invoice', ['foo' => 1], '_layouts.app')
     *
     * @param string                      $path   View name ('news.index').
     * @param array<string, mixed>|string $data   View data, or the layout when it is a string.
     * @param string|null                 $layout Layout that wraps the view.
     */
    function view(string $path, array|string $data = [], ?string $layout = null): string
    {
        if (is_string($data)) {
            $layout = $data;
            $data   = [];
        }

        return mucrm_view::render($path, $data, $layout);
    }
}

if (!function_exists('abort')) {
    /**
     * Stops the request and responds with the error page for the code (errors.404, errors.403...),
     * the same page the engine uses.
     *
     *   abort(404);   // for example, a product that does not exist
     *   abort(403);
     */
    function abort(int $code): never
    {
        mucrm_kernel::flush_output_buffers();
        \MUCRM\engine\http\status::send($code);

        echo mucrm_view::render_error($code);

        mucrm_kernel::terminate();
    }
}

// Inertia and Vite

if (!function_exists('inertia')) {
    /**
     * With no arguments: the inertia\manager (share, defer, optional, location...).
     * With a component: the Inertia response the handler returns.
     *
     *   return inertia('users/Index', ['users' => user::all()]);
     *   return inertia('shop::admin/Index');        // page from the shop module
     *   inertia()->share('app', ['name' => 'MUCRM']);
     *
     * @param array<string, mixed> $props
     */
    function inertia(?string $component = null, array $props = []): \MUCRM\engine\inertia\manager|\MUCRM\engine\inertia\response
    {
        $manager = \MUCRM\engine\inertia\manager::instance();

        return $component === null || $component === '' ? $manager : $manager->render($component, $props);
    }
}

if (!function_exists('inertia_location')) {
    /** Full visit to the URL (leaves Inertia: another site, a download...). */
    function inertia_location(string $url): never
    {
        \MUCRM\engine\inertia\manager::instance()->location($url);
    }
}

if (!function_exists('inertia_root')) {
    /** In the root view: the page JSON (data-page) and the div where Inertia mounts. */
    function inertia_root(string $id = 'app'): string
    {
        return \MUCRM\engine\inertia\manager::instance()->root($id);
    }
}

if (!function_exists('vite')) {
    /**
     * Tags for Vite entries: dev server (npm run dev) or build (npm run build).
     *
     *   <?= vite() ?>   // active theme entry: themes/{theme}/vue/app.js or react/app.jsx
     *
     * @param string|list<string>|null $entries Paths relative to the project root; empty = active theme.
     */
    function vite(string|array|null $entries = null): string
    {
        return \MUCRM\engine\support\vite::tags($entries);
    }
}

if (!function_exists('js_routes')) {
    /** Does not print routes. Kept for old root views that still call js_routes(). */
    function js_routes(): string
    {
        return \MUCRM\engine\support\js_routes::script();
    }
}

if (!function_exists('js_lang')) {
    /**
     * MUCRM Translator: catalog of the active language (plus fallback) in the HTML, so t()
     * works on the first paint (window.__MUCRM_TRANSLATOR__). Use it in the root view <head>,
     * before vite().
     */
    function js_lang(): string
    {
        return \MUCRM\engine\support\js_lang::script();
    }
}

if (!function_exists('js_websocket')) {
    /**
     * Notifications with no page reload in .mucrm.php views (Vue and React import
     * @mucrm/websocket instead). Put it in the layout; each message becomes an event:
     *
     *   <?= js_websocket() ?>
     *   <script>
     *       window.addEventListener('mucrm:notification', (event) => alert(event.detail.message))
     *   </script>
     *
     * Prints nothing when nobody is logged in or the WebSocket is off.
     */
    function js_websocket(): string
    {
        return \MUCRM\engine\websocket\endpoint::script();
    }
}

if (!function_exists('js_recovery')) {
    /**
     * Reloads the page when a build file fails to load, instead of leaving a blank screen,
     * and carries the texts of handleExpiredSession() (@mucrm/inertia). Use it in the root
     * view <head>, before vite().
     */
    function js_recovery(): string
    {
        return \MUCRM\engine\support\js_recovery::script();
    }
}

if (!function_exists('stack_styles')) {
    /** Styles collected by push_style() (use in the layout <head>). */
    function stack_styles(): string
    {
        return mucrm_view::stack('styles');
    }
}

if (!function_exists('stack_scripts')) {
    /** Scripts collected by push_script() (use before </body> in the layout). */
    function stack_scripts(): string
    {
        return mucrm_view::stack('scripts');
    }
}

if (!function_exists('push_style')) {
    /** Appends HTML to the style stack. */
    function push_style(string $content): void
    {
        mucrm_view::push('styles', $content);
    }
}

if (!function_exists('push_script')) {
    /** Appends HTML to the script stack. */
    function push_script(string $content): void
    {
        mucrm_view::push('scripts', $content);
    }
}

if (!function_exists('plug_style')) {
    /**
     * Appends a module's CSS to the style stack (app/modules/{module}/views/assets).
     *
     * @param string                $plugin Module name.
     * @param string                $path   Path inside views/assets.
     * @param array<string, string> $attrs  Extra attributes for the <link> tag.
     */
    function plug_style(string $plugin, string $path, array $attrs = []): void
    {
        $attributes = '';

        foreach ($attrs as $key => $value) {
            $attributes .= ' ' . $key . '="' . e((string) $value) . '"';
        }

        push_style('<link rel="stylesheet" href="' . e(plugin_src($plugin, $path)) . '"' . $attributes . '>');
    }
}

if (!function_exists('plug_script')) {
    /**
     * Appends a module's JS to the script stack (app/modules/{module}/views/assets).
     *
     * @param string                $plugin Module name.
     * @param string                $path   Path inside views/assets.
     * @param array<string, string> $attrs  Extra attributes for the <script> tag.
     */
    function plug_script(string $plugin, string $path, array $attrs = []): void
    {
        $attributes = '';

        foreach ($attrs as $key => $value) {
            $attributes .= ' ' . $key . '="' . e((string) $value) . '"';
        }

        push_script('<script src="' . e(plugin_src($plugin, $path)) . '"' . $attributes . '></script>');
    }
}

// Routes

if (!function_exists('to')) {
    /**
     * URL of a named route as a to_url object (so to('shop')->is_route() works).
     *
     * @param string               $name   Route name.
     * @param array<string, mixed> $params Route parameters.
     */
    function to(string $name, array $params = []): to_url
    {
        static $instances = [];

        $key = empty($params) ? $name : $name . ':' . serialize($params);

        if (!isset($instances[$key])) {
            $instances[$key] = new to_url($name, $params);
        }

        return $instances[$key];
    }
}

if (!function_exists('route')) {
    /**
     * Alias of to() that returns a string, kept for 2.0 compatibility. Use to().
     *
     * @param string               $name   Route name.
     * @param array<string, mixed> $params Route parameters; leftovers go on the query string.
     */
    function route(string $name, array $params = []): string
    {
        return (string) to($name, $params);
    }
}

if (!function_exists('redirect')) {
    /** Redirects to the URL and ends the request. */
    function redirect(string $url, int $status = 302): never
    {
        $status = \MUCRM\engine\inertia\manager::redirect_status($url, $status);

        \MUCRM\engine\http\headers::set('Location: ' . $url, true, $status);

        mucrm_kernel::terminate();
    }
}

// Assets

if (!function_exists('asset')) {
    /** URL of a file in public/: asset('images/logo.png'). */
    function asset(?string $path = null): string
    {
        return str::asset((string) $path);
    }
}

if (!function_exists('src')) {
    /** URL of a file in public/ (same as asset()). */
    function src(?string $path = null): string
    {
        return str::src((string) $path);
    }
}

if (!function_exists('resource')) {
    /** URL of a file in public/assets/. */
    function resource(?string $path = null): string
    {
        return str::resource((string) $path);
    }
}

if (!function_exists('theme_src')) {
    /** URL of a file in themes/{active theme}/assets/. */
    function theme_src(?string $path = null): string
    {
        return str::theme_src($path);
    }
}

if (!function_exists('theme_asset')) {
    /** Same as theme_src(). */
    function theme_asset(?string $path = null): string
    {
        return theme_src($path);
    }
}

if (!function_exists('plugin_src')) {
    /** URL of a file in app/modules/{module}/views/assets/. */
    function plugin_src(string $plugin, ?string $path = null): string
    {
        return str::plugin_src($plugin, $path);
    }
}

// SEO

if (!function_exists('title')) {
    /**
     * Page title (set by f_controller::title()), or the server name
     * (app.server.name). Already escaped for HTML.
     */
    function title(?string $title = null): string
    {
        $title = $_SESSION['__page_title'] ?? $title;

        return htmlspecialchars($title ?: (string) config('app.server.name'), ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('description')) {
    /** Page description (set by f_controller::title()). Already escaped for HTML. */
    function description(?string $description = null): string
    {
        $description = $_SESSION['__page_description'] ?? $description;

        return $description
            ? htmlspecialchars($description, ENT_QUOTES, 'UTF-8')
            : 'MUCRM: engine, ui e script de web.';
    }
}

if (!function_exists('image')) {
    /**
     * Share image for the page (set by f_controller::title()), or
     * images/og-default.jpg.
     */
    function image(?string $image = null): string
    {
        $image = $_SESSION['__page_image'] ?? $image;

        return $image ? htmlspecialchars($image, ENT_QUOTES, 'UTF-8') : asset('images/og-default.jpg');
    }
}

// Modules

if (!function_exists('plug')) {
    /**
     * Runs a module handler method: plug('post::web@index').
     *
     * @param string            $target Target in the form module::handler@method.
     * @param array<int, mixed> $args   Arguments for the method.
     */
    function plug(string $target, array $args = []): mixed
    {
        return str::plug($target, $args);
    }
}

if (!function_exists('module')) {
    /**
     * Runs a handler action ('module@action') or renders a module view
     * ('module:folder.view').
     *
     * @param string               $target Target.
     * @param array<string, mixed> $params Action arguments or view variables.
     */
    function module(string $target, array $params = []): mixed
    {
        if (str_contains($target, '@')) {
            [$module, $action] = explode('@', $target, 2);
            $moduleSlug        = strtolower($module);
            $handlerClass      = 'MUCRM\\modules\\' . $moduleSlug . '\\handlers\\' . strtolower($module) . '_handler';

            if (!class_exists($handlerClass)) {
                foreach (glob(app_path("modules/{$moduleSlug}/handlers/**/*.php")) ?: [] as $file) {
                    $class = mucrm_class_from_file($file);

                    if ($class !== null && class_exists($class) && method_exists($class, $action)) {
                        $handlerClass = $class;

                        break;
                    }
                }
            }

            if (!class_exists($handlerClass)) {
                throw new \RuntimeException("Handler não encontrado para {$target}");
            }

            $handler = new $handlerClass();
            $req     = mucrm_container::has('request') ? mucrm_container::get('request') : mucrm_request::capture();
            $res     = mucrm_container::has('response') ? mucrm_container::get('response') : new mucrm_response();

            return $handler->{$action}($req, $res, ...array_values($params));
        }

        if (str_contains($target, ':')) {
            [$module, $viewPath] = explode(':', $target, 2);
            $viewPath            = str_replace('.', '/', $viewPath);

            return mucrm_view::render("{$module}.{$viewPath}", $params);
        }

        if (str_contains($target, '.')) {
            return mucrm_view::render($target, $params);
        }

        throw new \InvalidArgumentException("Formato module() inválido: {$target}");
    }
}

// Cache and collections

if (!function_exists('cache')) {
    /**
     * File cache store: cache()->remember('key', 10, fn () => ...).
     *
     * @param string|null $store Store name; default: 'default'.
     */
    function cache(?string $store = null): mucrm_cache_store
    {
        return cache_manager::store($store ?? 'default');
    }
}

if (!function_exists('flag')) {
    /**
     * Feature flag on the container: on, off, or a stable fraction by key.
     *
     *   flag('checkout_v2');
     *   flag('new_dashboard', $userId);
     *
     * Define and override with app('flag')->define(...) / activate() / ratio().
     */
    function flag(string $name, string|int|null $for = null): bool
    {
        if (!mucrm_container::has('flag')) {
            mucrm_container::set('flag', new \MUCRM\engine\support\flag());
        }

        /** @var \MUCRM\engine\support\flag $flags */
        $flags = mucrm_container::get('flag');

        return $flags->active($name, $for);
    }
}

if (!function_exists('collect')) {
    /** Builds a collection: collect([1, 2, 3])->sum(...). */
    function collect(mixed $items = []): collection
    {
        return new collection($items);
    }
}

if (!function_exists('raw')) {
    /**
     * Raw SQL expression (shortcut for DB::raw()).
     *
     * @param string $expression
     * @return \MUCRM\engine\eloquent\query\expression
     */
    function raw(string $expression): \MUCRM\engine\eloquent\query\expression
    {
        return new \MUCRM\engine\eloquent\query\expression($expression);
    }
}

// Date and time
// date() and time() are PHP built-ins: use format_date() and current_time().

if (!function_exists('now')) {
    /**
     * Current date and time as a fluent time instance.
     * For example: now()->add_days(7), now()->sub_hours(2), now()->format('d/m/Y H:i')
     */
    function now(\DateTimeZone|string|null $timezone = null): mucrm_time
    {
        return mucrm_time::now(is_string($timezone) ? new \DateTimeZone($timezone) : $timezone);
    }
}

if (!function_exists('today')) {
    /** Today at 00:00:00. */
    function today(\DateTimeZone|string|null $timezone = null): mucrm_time
    {
        return now($timezone)->start_of_day();
    }
}

if (!function_exists('yesterday')) {
    /** Yesterday at 00:00:00. */
    function yesterday(\DateTimeZone|string|null $timezone = null): mucrm_time
    {
        return today($timezone)->sub_days(1);
    }
}

if (!function_exists('tomorrow')) {
    /** Tomorrow at 00:00:00. */
    function tomorrow(\DateTimeZone|string|null $timezone = null): mucrm_time
    {
        return today($timezone)->add_days(1);
    }
}

if (!function_exists('carbon')) {
    /**
     * Turns a value into a time instance (MUCRM's "carbon").
     * Accepts null (now), a string, a timestamp (int), or DateTimeInterface.
     * Returns null when the value is not a valid date.
     */
    function carbon(mixed $value = null, \DateTimeZone|string|null $timezone = null): ?mucrm_time
    {
        $timezone = is_string($timezone) ? new \DateTimeZone($timezone) : $timezone;

        if ($value === null) {
            return mucrm_time::now($timezone);
        }

        if (is_int($value) || (is_string($value) && preg_match('/^-?\d{9,}$/', trim($value)))) {
            $time = new mucrm_time('@' . (int) $value);

            return $time->setTimezone($timezone ?? new \DateTimeZone(date_default_timezone_get()));
        }

        if ($value instanceof \DateTimeInterface) {
            $value = \DateTime::createFromInterface($value);
        }

        if (is_string($value) && trim($value) === '') {
            return null;
        }

        if (!is_string($value) && !$value instanceof \DateTime) {
            return null;
        }

        return mucrm_time::parse($value, $timezone);
    }
}

if (!function_exists('timestamp')) {
    /** Unix timestamp of now, or of the given value (null if invalid). */
    function timestamp(mixed $value = null): ?int
    {
        return carbon($value)?->getTimestamp();
    }
}

if (!function_exists('diff_for_humans')) {
    /** Friendly difference from now: "2 days ago", "in 3 hours", "yesterday". Empty if invalid. */
    function diff_for_humans(mixed $value): string
    {
        return carbon($value)?->diff_for_humans() ?? '';
    }
}

if (!function_exists('format_date')) {
    /** Formats a date (default d/m/Y). Empty if the value is invalid. */
    function format_date(mixed $value = null, string $format = 'd/m/Y'): string
    {
        return carbon($value)?->format($format) ?? '';
    }
}

if (!function_exists('current_time')) {
    /** Current time, formatted (default H:i:s). */
    function current_time(string $format = 'H:i:s'): string
    {
        return now()->format($format);
    }
}

// Strings

if (!function_exists('str')) {
    /**
     * With no argument: the str class (str()->uuid()).
     * With text: a fluent wrapper (str('Item Name')->slug()->to_string()).
     */
    function str(?string $value = null): str|stringable
    {
        return $value === null ? new str() : new stringable($value);
    }
}

if (!function_exists('slug')) {
    /** Slug: "Legendary Sword" → "legendary-sword". */
    function slug(string $value, string $divider = '-'): string
    {
        return str::slugfy($value, $divider);
    }
}

if (!function_exists('camel')) {
    /** camelCase: "item name" → "itemName". */
    function camel(string $value): string
    {
        return str::camel($value);
    }
}

if (!function_exists('snake')) {
    /** snake_case: "ItemName" → "item_name". */
    function snake(string $value, string $delimiter = '_'): string
    {
        return str::snake($value, $delimiter);
    }
}

if (!function_exists('studly')) {
    /** StudlyCase: "item_name" → "ItemName". */
    function studly(string $value): string
    {
        return str::studly($value);
    }
}

if (!function_exists('kebab')) {
    /** kebab-case: "ItemName" → "item-name". */
    function kebab(string $value): string
    {
        return str::kebab($value);
    }
}

if (!function_exists('limit')) {
    /** Limits characters (multibyte-safe). */
    function limit(?string $value, int $limit = 100, string $end = '...'): string
    {
        return str::limit((string) $value, $limit, $end);
    }
}

if (!function_exists('excerpt')) {
    /** Plain-text excerpt (strips HTML) without breaking words. */
    function excerpt(?string $value, int $length = 160, string $end = '...'): string
    {
        return str::excerpt($value, $length, $end);
    }
}

if (!function_exists('words')) {
    /** Limits the number of words. */
    function words(?string $value, int $words = 100, string $end = '...'): string
    {
        return str::words((string) $value, $words, $end);
    }
}

if (!function_exists('uuid')) {
    /** UUID v4. */
    function uuid(): string
    {
        return str::uuid();
    }
}

if (!function_exists('ulid')) {
    /** ULID (26 characters, ordered by time). */
    function ulid(): string
    {
        return str::ulid();
    }
}

// Arrays (dot notation: "a.b.c")

if (!function_exists('array_get')) {
    /** Reads a value from an array or object by dot notation: array_get($data, 'user.name'). */
    function array_get(mixed $array, string|int|null $key, mixed $default = null): mixed
    {
        if ($key === null) {
            return $array;
        }

        if (is_array($array) && array_key_exists($key, $array)) {
            return $array[$key];
        }

        if ($array instanceof \ArrayAccess && $array->offsetExists($key)) {
            return $array[$key];
        }

        foreach (explode('.', (string) $key) as $segment) {
            if (is_array($array) && array_key_exists($segment, $array)) {
                $array = $array[$segment];
            } elseif ($array instanceof \ArrayAccess && $array->offsetExists($segment)) {
                $array = $array[$segment];
            } elseif (is_object($array) && isset($array->{$segment})) {
                $array = $array->{$segment};
            } else {
                return value($default);
            }
        }

        return $array;
    }
}

if (!function_exists('array_set')) {
    /** Sets a value by dot notation (changes the array by reference and returns it). */
    function array_set(array &$array, string|int|null $key, mixed $value): array
    {
        if ($key === null) {
            return $array = (array) $value;
        }

        $segments = explode('.', (string) $key);
        $current  = &$array;

        foreach ($segments as $index => $segment) {
            if ($index === count($segments) - 1) {
                $current[$segment] = $value;
                break;
            }

            if (!isset($current[$segment]) || !is_array($current[$segment])) {
                $current[$segment] = [];
            }

            $current = &$current[$segment];
        }

        unset($current);

        return $array;
    }
}

if (!function_exists('array_has')) {
    /** true when EVERY key (dot notation) exists. */
    function array_has(mixed $array, string|int|array $keys): bool
    {
        $keys = (array) $keys;

        if ($keys === [] || (!is_array($array) && !$array instanceof \ArrayAccess)) {
            return false;
        }

        $missing = new \stdClass();

        foreach ($keys as $key) {
            if (array_get($array, $key, $missing) === $missing) {
                return false;
            }
        }

        return true;
    }
}

if (!function_exists('array_except')) {
    /** Drops the given keys (dot notation is allowed). */
    function array_except(array $array, string|int|array $keys): array
    {
        foreach ((array) $keys as $key) {
            if (array_key_exists($key, $array)) {
                unset($array[$key]);
                continue;
            }

            $segments = explode('.', (string) $key);
            $last     = array_pop($segments);
            $current  = &$array;
            $found    = true;

            foreach ($segments as $segment) {
                if (!isset($current[$segment]) || !is_array($current[$segment])) {
                    $found = false;
                    break;
                }

                $current = &$current[$segment];
            }

            if ($found) {
                unset($current[$last]);
            }

            unset($current);
        }

        return $array;
    }
}

if (!function_exists('array_only')) {
    /** Keeps only the given keys (top level). */
    function array_only(array $array, string|int|array $keys): array
    {
        return array_intersect_key($array, array_flip((array) $keys));
    }
}

if (!function_exists('array_flatten')) {
    /** Flattens nested arrays into a list (optionally only $depth levels). */
    function array_flatten(iterable $array, int|float $depth = INF): array
    {
        $result = [];

        foreach ($array as $item) {
            if (!is_array($item)) {
                $result[] = $item;
            } elseif ($depth <= 1) {
                array_push($result, ...array_values($item));
            } else {
                array_push($result, ...array_flatten($item, $depth - 1));
            }
        }

        return $result;
    }
}

// array_first()/array_last() are built-in on PHP 8.5+ (and arrive earlier via
// symfony/polyfill-php85). Same signature here for PHP 8.1 through 8.4, so the
// result matches on every version. To filter with a callback: collect($items)->first(fn ...).
if (!function_exists('array_first')) {
    /** First value in the array, or null when it is empty. */
    function array_first(array $array): mixed
    {
        return $array === [] ? null : $array[array_key_first($array)];
    }
}

if (!function_exists('array_last')) {
    /** Last value in the array, or null when it is empty. */
    function array_last(array $array): mixed
    {
        return $array === [] ? null : $array[array_key_last($array)];
    }
}

// Application and environment

if (!function_exists('app')) {
    /**
     * With no argument: the core\container. With an id: the service registered on it.
     * For example: app('report'), app()->has('report')
     *
     * Boot services (db, router, auth.*) live on eloquent\container, not this one.
     */
    function app(?string $id = null): mixed
    {
        return $id === null ? new mucrm_container() : mucrm_container::get($id);
    }
}

if (!function_exists('storage_path')) {
    /** Absolute path inside storage/. */
    function storage_path(string $path = ''): string
    {
        return base_path('storage' . ($path !== '' ? '/' . ltrim(str_replace('\\', '/', $path), '/') : ''));
    }
}

if (!function_exists('resource_path')) {
    /** Absolute path inside resources/. */
    function resource_path(string $path = ''): string
    {
        return base_path('resources' . ($path !== '' ? '/' . ltrim(str_replace('\\', '/', $path), '/') : ''));
    }
}

if (!function_exists('is_local')) {
    /** config('system.environment') equals "local". */
    function is_local(): bool
    {
        return strtolower((string) config('system.environment', 'local')) === 'local';
    }
}

if (!function_exists('is_production')) {
    /** config('system.environment') equals "production". */
    function is_production(): bool
    {
        return strtolower((string) config('system.environment', 'local')) === 'production';
    }
}

if (!function_exists('is_debug')) {
    /** config('system.debug'). */
    function is_debug(): bool
    {
        return (bool) config('system.debug', false);
    }
}

// Current and previous URL

if (!function_exists('current_url')) {
    /** Current URL without the query string (honors system.url). */
    function current_url(): string
    {
        $base = parse_url(url_manager::get_base_url());
        $uri  = (string) ($_SERVER['REQUEST_URI'] ?? '');

        if ($uri === '') {
            return url_manager::get_base_url();
        }

        $path   = '/' . ltrim((string) parse_url($uri, PHP_URL_PATH), '/');
        $scheme = $base['scheme'] ?? 'http';
        $host   = $base['host'] ?? 'localhost';
        $port   = isset($base['port']) ? ':' . $base['port'] : '';

        return "{$scheme}://{$host}{$port}{$path}";
    }
}

if (!function_exists('previous_url')) {
    /**
     * Previous URL (Referer) only when it is the same host; otherwise the fallback
     * (or the base URL). Same safety rule as request->back().
     */
    function previous_url(?string $fallback = null): string
    {
        $fallback = $fallback ?? url_manager::get_base_url();
        $referer  = (string) ($_SERVER['HTTP_REFERER'] ?? '');

        if ($referer === '' || !preg_match('#^https?://#i', $referer)) {
            return $fallback;
        }

        $host    = parse_url($referer, PHP_URL_HOST);
        $current = parse_url(url_manager::get_base_url(), PHP_URL_HOST) ?? 'localhost';

        return $host && strcasecmp((string) $host, (string) $current) === 0 ? $referer : $fallback;
    }
}

if (!function_exists('intended_url')) {
    /**
     * Safe return URL for flows such as a language switch.
     * Order: `redirect` query (relative path or same host) → safe Referer → fallback.
     *
     * For example: redirect(intended_url(route('home')));
     * Link: route('locale.switch', ['locale' => 'en', 'redirect' => '/company'])
     */
    function intended_url(?string $fallback = null, string $queryKey = 'redirect'): string
    {
        $fallback  = $fallback ?? url_manager::get_base_url();
        $candidate = (string) ($_GET[$queryKey] ?? '');

        if ($candidate !== '' && mucrm_is_safe_return_url($candidate)) {
            return $candidate;
        }

        return previous_url($fallback);
    }
}

if (!function_exists('mucrm_is_safe_return_url')) {
    /**
     * Relative path (/…) or http(s) URL on the same host. Blocks //, javascript:, and the like.
     *
     * @internal
     */
    function mucrm_is_safe_return_url(string $url): bool
    {
        if ($url === '' || preg_match('/[\x00-\x1f\x7f]/', $url)) {
            return false;
        }

        if (str_starts_with($url, '/') && !str_starts_with($url, '//')) {
            return true;
        }

        if (!preg_match('#^https?://#i', $url)) {
            return false;
        }

        $host    = parse_url($url, PHP_URL_HOST);
        $current = parse_url(url_manager::get_base_url(), PHP_URL_HOST) ?? 'localhost';

        return $host !== null && $host !== false
            && strcasecmp((string) $host, (string) $current) === 0;
    }
}

if (!function_exists('query_string')) {
    /**
     * Current query string (without "?"), optionally merged.
     * Null values in $merge drop the key. For example: query_string(['page' => 2])
     */
    function query_string(array $merge = []): string
    {
        parse_str((string) ($_SERVER['QUERY_STRING'] ?? ''), $query);

        foreach ($merge as $key => $value) {
            if ($value === null) {
                unset($query[$key]);
            } else {
                $query[$key] = $value;
            }
        }

        return http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }
}

// Security

if (!function_exists('bcrypt')) {
    /** Password hash (same algorithm as hash::make). */
    function bcrypt(string $value, array $options = []): string
    {
        return mucrm_hash::make($value, $options);
    }
}

if (!function_exists('hash_check')) {
    /** Checks the password against the hash (empty or null hash returns false). */
    function hash_check(string $value, ?string $hashed): bool
    {
        return $hashed !== null && $hashed !== '' && mucrm_hash::check($value, $hashed);
    }
}

if (!function_exists('encrypt')) {
    /** Encrypts any serializable value (crypt::encrypt). */
    function encrypt(mixed $value): string
    {
        return mucrm_crypt::encrypt($value);
    }
}

if (!function_exists('decrypt')) {
    /** Decrypts a payload produced by encrypt(). */
    function decrypt(string $payload): mixed
    {
        return mucrm_crypt::decrypt($payload);
    }
}

if (!function_exists('csrf_field')) {
    /** Hidden field with the CSRF token (same as csrf()). */
    function csrf_field(): string
    {
        return csrf();
    }
}

if (!function_exists('random')) {
    /** Cryptographically secure random alphanumeric string. */
    function random(int $length = 16): string
    {
        return str::random($length);
    }
}

// Request input

if (!function_exists('input')) {
    /** Request input value (dot notation allowed), or all data. */
    function input(?string $key = null, mixed $default = null): mixed
    {
        return $key === null ? request()->all() : request()->input($key, $default);
    }
}

if (!function_exists('cookie')) {
    /** Reads a request cookie (or all of them, with no key). */
    function cookie(?string $key = null, mixed $default = null): mixed
    {
        if ($key === null) {
            return $_COOKIE;
        }

        return $_COOKIE[$key] ?? $default;
    }
}

// Utilities

if (!function_exists('value')) {
    /** Returns the value, calling it first when it is a Closure. */
    function value(mixed $value, mixed ...$args): mixed
    {
        return $value instanceof \Closure ? $value(...$args) : $value;
    }
}

if (!function_exists('blank')) {
    /** true for null, empty/whitespace strings, empty arrays, and empty Countable. 0 and false are not blank. */
    function blank(mixed $value): bool
    {
        return match (true) {
            $value === null                     => true,
            is_string($value)                   => trim($value) === '',
            is_bool($value), is_numeric($value) => false,
            $value instanceof \Countable        => count($value) === 0,
            is_array($value)                    => $value === [],
            $value instanceof \Stringable       => trim((string) $value) === '',
            default                             => empty($value),
        };
    }
}

if (!function_exists('filled')) {
    /** Whether the value is filled (the opposite of blank()). */
    function filled(mixed $value): bool
    {
        return !blank($value);
    }
}

if (!function_exists('filled_any')) {
    /** true when at least one value is filled. */
    function filled_any(mixed ...$values): bool
    {
        foreach ($values as $value) {
            if (filled($value)) {
                return true;
            }
        }

        return false;
    }
}

if (!function_exists('filled_all')) {
    /** true when every value is filled (false with no arguments). */
    function filled_all(mixed ...$values): bool
    {
        if ($values === []) {
            return false;
        }

        foreach ($values as $value) {
            if (blank($value)) {
                return false;
            }
        }

        return true;
    }
}

if (!function_exists('optional')) {
    /**
     * Null-safe access: optional($user)->name. With a callback, runs only when the value is not null.
     */
    function optional(mixed $value = null, ?callable $callback = null): mixed
    {
        if ($callback !== null) {
            return $value === null ? null : $callback($value);
        }

        return new mucrm_optional($value);
    }
}

if (!function_exists('tap')) {
    /** Runs the callback with the value and returns the value itself. */
    function tap(mixed $value, ?callable $callback = null): mixed
    {
        if ($callback !== null) {
            $callback($value);
        }

        return $value;
    }
}

if (!function_exists('class_names')) {
    /**
     * Builds a CSS class string.
     * For example: class_names('btn', ['btn-primary' => $active, 'hidden' => false]) yields "btn btn-primary"
     */
    function class_names(mixed ...$classes): string
    {
        $output = [];

        foreach ($classes as $class) {
            foreach ((array) $class as $key => $value) {
                if (is_int($key)) {
                    if (is_string($value) && trim($value) !== '') {
                        $output[] = trim($value);
                    }
                } elseif ($value) {
                    $output[] = trim((string) $key);
                }
            }
        }

        return implode(' ', array_values(array_unique(array_filter($output, static fn ($item) => $item !== ''))));
    }
}

// Debug and logs
// dump() and dd() come from symfony/var-dumper (already installed); the fallbacks below
// are used only when the package is missing.

if (!function_exists('dump')) {
    /**
     * Prints the values with var_dump() (fallback, without symfony/var-dumper).
     *
     * @return mixed The first value.
     */
    function dump(mixed ...$values): mixed
    {
        foreach ($values as $value) {
            var_dump($value);
        }

        return $values[0] ?? null;
    }
}

if (!function_exists('dd')) {
    /** Prints the values and ends the script (fallback, without symfony/var-dumper). */
    function dd(mixed ...$values): never
    {
        dump(...$values);

        exit(1);
    }
}

if (!function_exists('request_id')) {
    /** Id of the current cycle (request or job). Null outside that context. */
    function request_id(): ?string
    {
        return mucrm_request_context::id();
    }
}

if (!function_exists('__')) {
    /**
     * Translates a key from the engine catalog (or from lang/ in the app).
     *
     *   __('validation.required', ['attribute' => 'Email']);
     *
     * @param array<string, scalar|null> $replace
     */
    function __(string $key, array $replace = [], ?string $locale = null): string
    {
        return mucrm_translator::get($key, $replace, $locale);
    }
}

if (!function_exists('trans')) {
    /**
     * Alias of __().
     *
     * @param array<string, scalar|null> $replace
     */
    function trans(string $key, array $replace = [], ?string $locale = null): string
    {
        return __($key, $replace, $locale);
    }
}

if (!function_exists('trans_choice')) {
    /**
     * Translates with pluralization (:count and segments split by |).
     *
     * @param array<string, scalar|null> $replace
     */
    function trans_choice(string $key, int|float $number, array $replace = [], ?string $locale = null): string
    {
        return mucrm_translator::choice($key, $number, $replace, $locale);
    }
}

if (!function_exists('logger')) {
    /**
     * With no message: returns the default channel writer (logger()->error('...')).
     * With a message: writes at the given level (default "debug").
     */
    function logger(?string $message = null, array $context = [], string $level = 'debug'): ?\MUCRM\engine\support\log_writer
    {
        if ($message === null) {
            return mucrm_log::channel(mucrm_log::DEFAULT_CHANNEL);
        }

        mucrm_log::write($level, $message, $context);

        return null;
    }
}

if (!function_exists('info')) {
    /** Writes a log message at info level. */
    function info(string $message, array $context = []): void
    {
        mucrm_log::info($message, $context);
    }
}

if (!function_exists('report')) {
    /**
     * Reports an exception without stopping execution: a log with stack trace, once per
     * window, and a send to system.log.report_to when that is set (exception_reporter).
     * A string message goes straight to the log as error.
     */
    function report(\Throwable|string $exception, array $context = []): void
    {
        if (is_string($exception)) {
            mucrm_log::error($exception, $context);

            return;
        }

        \MUCRM\engine\support\exception_reporter::report($exception, $context);
    }
}

if (!function_exists('ray')) {
    /**
     * Optional Ray integration (spatie/ray). Does nothing when the package is missing.
     */
    function ray(mixed ...$values): mixed
    {
        if (class_exists(\Spatie\Ray\Ray::class)) {
            return (new \Spatie\Ray\Ray())->send(...$values);
        }

        return null;
    }
}

// Project helpers (bootstrap/helpers.php)

$helpers_path_bootstrap = base_path('bootstrap/helpers.php');

if (is_file($helpers_path_bootstrap)) {
    require_once $helpers_path_bootstrap;
}
