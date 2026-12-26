<?php

namespace MUCRM\engine\inertia;

use MUCRM\engine\inertia\props\{always_prop, defer_prop, merge_prop, optional_prop};
use MUCRM\engine\support\{js_routes, request, url_manager, vite};

/**
 * The server side of Inertia (pages in Vue or React that get their data from PHP). "Props" are
 * the data each page receives. This class keeps the props sent to every page, the version of the
 * build files, the root view (the HTML around the app), and creates the responses.
 *
 *   return inertia('users/Index', ['users' => user::all()]);
 *
 * Nothing to register: every page already receives errors, auth (one entry per
 * signed-in guard, e.g. auth.user and auth.admin), and app.name. What the app
 * sends on every page lives in config/inertia.php under 'shared':
 *
 *   'shared' => [
 *       'store' => fn () => ['name' => config('app.server.name')],
 *       'menu'  => fn () => category::menu(),
 *   ],
 *
 * A module, handler, or middleware can also share on the spot:
 *
 *   inertia()->share('cart', fn () => cart::summary());
 *   inertia()->share('auth.permissions', fn () => auth('admin')?->permissions());
 *
 * With no config: root view "app", and the version is a hash of the build's manifest.json.
 */
final class manager
{
    private const CLEAR_HISTORY = '__inertia_clear_history';

    private const FLASH = '__inertia_flash';

    private const JSON_BOOT = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG
        | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR;

    private static ?self $instance = null;

    /** @var array<string, mixed> */
    private array $shared = [];

    /** @var array<string, true> Default props removed with forget(). */
    private array $forgotten = [];

    private ?string $root_view = null;

    /** @var array<string, mixed>|null Data of the page while its HTML is being produced. */
    private ?array $page = null;

    /** The single object used during the whole request. */
    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    /** Forgets everything (props, version, root view). Used between tests. */
    public static function flush(): void
    {
        self::$instance = null;
    }

    // Request

    /** The request came from the Inertia client (X-Inertia header). */
    public static function is_inertia_request(?array $server = null): bool
    {
        $server ??= $_SERVER;

        return strcasecmp((string) ($server['HTTP_X_INERTIA'] ?? ''), 'true') === 0;
    }

    /**
     * Status to use in a redirect of an Inertia visit. For another site it is 409 (with the
     * X-Inertia-Location header, the browser leaves Inertia and opens it). After PUT, PATCH or
     * DELETE it is 303, so the browser opens the new page with GET.
     */
    public static function redirect_status(string $url, int $status = 302): int
    {
        if (!self::is_inertia_request()) {
            return $status;
        }

        if (self::is_external($url)) {
            self::instance()->location($url);
        }

        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

        if ($status === 302 && in_array($method, ['PUT', 'PATCH', 'DELETE'], true)) {
            return 303;
        }

        return $status;
    }

    private static function is_external(string $url): bool
    {
        if (!preg_match('#^https?://#i', $url)) {
            return false;
        }

        $host    = parse_url($url, PHP_URL_HOST);
        $current = parse_url(url_manager::get_base_url(), PHP_URL_HOST) ?: 'localhost';

        return is_string($host) && $host !== '' && strcasecmp($host, (string) $current) !== 0;
    }

    // Configuration

    /**
     * Sends a prop to every page, from anywhere in the app. A closure runs only when the prop is
     * really sent, after the handler. A key with a dot goes inside another prop:
     * share('auth.permissions', ...) becomes auth.permissions.
     *
     * @param string|array<string, mixed> $key
     */
    public function share(string|array $key, mixed $value = null): self
    {
        foreach (is_array($key) ? $key : [$key => $value] as $name => $item) {
            $name = (string) $name;

            $this->shared[$name] = $item;
            unset($this->forgotten[$name]);
        }

        return $this;
    }

    /**
     * Drops a shared prop, including the defaults (errors, auth, app).
     *
     *   inertia()->forget('auth');
     */
    public function forget(string ...$keys): self
    {
        foreach ($keys as $key) {
            unset($this->shared[$key]);
            $this->forgotten[$key] = true;
        }

        return $this;
    }

    /**
     * One prop shared by the app, or all of them with no key. The ones the framework sends by
     * itself are not here; see shared_props().
     */
    public function get_shared(?string $key = null, mixed $default = null): mixed
    {
        if ($key === null) {
            return $this->shared;
        }

        return array_key_exists($key, $this->shared) ? $this->shared[$key] : $default;
    }

    /** Forgets the shared props and the ones removed with forget(). */
    public function flush_shared(): self
    {
        $this->shared    = [];
        $this->forgotten = [];

        return $this;
    }

    /**
     * Shared props as the page receives them: the framework's, then the ones in config/inertia.php
     * ('shared'), then the ones from inertia()->share(). On a repeated name, the last one stays.
     *
     * @return array<string, mixed>
     */
    public function shared_props(): array
    {
        $fromConfig = self::config('inertia.shared');
        $fromConfig = is_array($fromConfig) ? $fromConfig : [];

        $props = array_diff_key(array_merge($this->defaults(), $fromConfig, $this->shared), $this->forgotten);

        return self::nest($props);
    }

    /** View (.mucrm.php) with the HTML of the first visit (config inertia.root_view, default: app). */
    public function set_root_view(string $view): self
    {
        $this->root_view = $view;

        return $this;
    }

    /** Name of the root view in use. */
    public function get_root_view(): string
    {
        return $this->root_view ?? (string) (self::config('inertia.root_view') ?: 'app');
    }

    /**
     * Version of the build files: a hash of public/build/manifest.json. When the browser has another
     * version, the next visit reloads the whole page to get the new files.
     */
    public function get_version(): string
    {
        return (string) vite::manifest_hash();
    }

    /**
     * Does the browser have old build files? Only on a GET made by Inertia. The answer is then a
     * 409, which makes the browser reload the whole page.
     *
     * @param array<string, mixed>|null $server  Defaults to $_SERVER.
     * @param string|null               $version Version of the page. Empty: get_version().
     */
    public function version_conflict(?array $server = null, ?string $version = null): bool
    {
        $server ??= $_SERVER;

        if (!self::is_inertia_request($server) || strtoupper((string) ($server['REQUEST_METHOD'] ?? 'GET')) !== 'GET') {
            return false;
        }

        // '*' accepts any version (test_case::get_inertia() sends it).
        if (($server['HTTP_X_INERTIA_VERSION'] ?? '') === '*') {
            return false;
        }

        return (string) ($server['HTTP_X_INERTIA_VERSION'] ?? '') !== ($version ?? $this->get_version());
    }

    /** Full URL of the request (sent with the 409 above). */
    public static function full_url(?array $server = null): string
    {
        $server ??= $_SERVER;
        $base   = parse_url(url_manager::get_base_url());
        $scheme = $base['scheme'] ?? 'http';
        $host   = ($base['host'] ?? 'localhost') . (isset($base['port']) ? ':' . $base['port'] : '');

        return $scheme . '://' . $host . '/' . ltrim((string) ($server['REQUEST_URI'] ?? '/'), '/');
    }

    /**
     * Props every page gets with no configuration.
     *
     * @return array<string, mixed>
     */
    private function defaults(): array
    {
        return [
            'errors'         => $this->always(static fn () => self::validation_errors()),
            'auth'           => static fn () => self::auth_props(),
            'app'            => static fn () => ['name' => (string) (self::config('app.server.name') ?: 'MUCRM')],
            'can'            => static fn () => self::permission_props(),
            'locale'         => static fn () => \MUCRM\engine\support\translator::get_locale(),
            'fallbackLocale' => static fn () => \MUCRM\engine\support\translator::get_fallback(),
        ];
    }

    /**
     * { 'admin.access': true, 'product.create': false, ... }: the answers of the permissions that
     * depend only on the user. The ones that need a model (product.edit, $product) are not here:
     * send them together with the item.
     *
     * @return array<string, bool>|\stdClass
     */
    private static function permission_props(): array|\stdClass
    {
        $can = \MUCRM\engine\auth\permissions::for_current_user();

        return $can === [] ? new \stdClass() : $can;
    }

    /**
     * Validation errors from the session: one message per field.
     *
     * @return array<string, string>|\stdClass
     */
    private static function validation_errors(): array|\stdClass
    {
        $raw = $_SESSION['__flash_errors'] ?? [];
        unset($_SESSION['__flash_errors']);

        if (!is_array($raw) || $raw === []) {
            return new \stdClass();
        }

        $errors = [];

        foreach ($raw as $field => $message) {
            $errors[(string) $field] = is_array($message)
                ? (string) ($message[0] ?? reset($message) ?: '')
                : (string) $message;
        }

        return $errors;
    }

    /**
     * { user: {id, name} | null, admin: {...}, ... }: one entry per signed-in guard.
     *
     * @return array<string, array{id: mixed, name: mixed}|null>
     */
    private static function auth_props(): array
    {
        $props = ['user' => null];

        foreach (\MUCRM\engine\support\auth\auth::guards() as $guard) {
            $user = \MUCRM\engine\support\auth\auth::user($guard);

            $props[$guard] = $user ? ['id' => $user->id ?? null, 'name' => $user->name ?? null] : null;
        }

        return $props;
    }

    /**
     * Puts 'auth.admin' => x inside auth: ['admin' => x]. If auth already exists, the two are
     * joined (the inner value is calculated only when the prop is sent).
     *
     * @param array<string, mixed> $props
     * @return array<string, mixed>
     */
    private static function nest(array $props): array
    {
        $nested = [];
        $tree   = [];

        foreach ($props as $key => $value) {
            if (!str_contains($key, '.')) {
                $nested[$key] = $value;
                continue;
            }

            $node = &$tree;

            foreach (explode('.', $key) as $segment) {
                if (!isset($node[$segment]) || !is_array($node[$segment])) {
                    $node[$segment] = [];
                }

                $node = &$node[$segment];
            }

            $node = $value;
            unset($node);
        }

        foreach ($tree as $key => $children) {
            if (!array_key_exists($key, $nested)) {
                $nested[$key] = $children;
                continue;
            }

            $base = $nested[$key];

            $nested[$key] = static function () use ($base, $children) {
                if ($base instanceof props\prop) {
                    $base = $base->resolve();
                } elseif ($base instanceof \Closure) {
                    $base = $base();
                }

                if (is_object($base) && method_exists($base, 'to_array')) {
                    $base = $base->to_array();
                }

                return array_replace_recursive(is_array($base) ? $base : (array) $base, $children);
            };
        }

        return $nested;
    }

    private static function config(string $key): mixed
    {
        return function_exists('config') ? config($key) : null;
    }

    // Responses

    /**
     * Response for a page: HTML on the first visit, JSON on the next ones.
     *
     * @param string               $component Page, relative to pages/ ('users/Index')
     *                                        or from a module ('shop::admin/Index').
     * @param array<string, mixed> $props
     */
    public function render(string $component, array $props = []): response
    {
        return new response($this, $component, $props, $this->get_root_view());
    }

    /**
     * Opens the URL with a full page load. Use it to leave Inertia (another site, a download, a
     * page without Inertia). On a request that is not from Inertia, it is a normal redirect.
     */
    public function location(string $url): never
    {
        if (!\MUCRM\engine\http\headers::sent()) {
            if (self::is_inertia_request()) {
                \MUCRM\engine\http\status::send(409);
                \MUCRM\engine\http\headers::set('X-Inertia-Location: ' . $url);
            } else {
                \MUCRM\engine\http\headers::set('Location: ' . $url, true, 302);
            }
        }

        \MUCRM\engine\core\kernel::terminate();
    }

    /** Makes the browser delete the encrypted history when it receives the next page. */
    public function clear_history(): self
    {
        $_SESSION[self::CLEAR_HISTORY] = true;

        return $this;
    }

    /** Was clear_history() called? Reading it also turns it off. */
    public function pull_clear_history(): bool
    {
        $clear = !empty($_SESSION[self::CLEAR_HISTORY]);
        unset($_SESSION[self::CLEAR_HISTORY]);

        return $clear;
    }

    /**
     * Data for the next page only (page.flash in the browser), such as a "Saved!" message. Unlike
     * a prop, it does not come back when the visitor uses the browser's back button.
     *
     *   inertia()->flash('toast', ['type' => 'success', 'text' => 'Saved!']);
     *   res()->to('users.index');
     *
     * res()->success('Saved!') also lands in page.flash, as { success: 'Saved!' }.
     * Same for error(), warning(), and info().
     *
     * @param string|array<string, mixed> $key
     */
    public function flash(string|array $key, mixed $value = null): self
    {
        $flash = is_array($_SESSION[self::FLASH] ?? null) ? $_SESSION[self::FLASH] : [];

        $_SESSION[self::FLASH] = is_array($key) ? array_merge($flash, $key) : array_merge($flash, [$key => $value]);

        return $this;
    }

    /**
     * Returns the flash data (inertia()->flash(), res()->success(), res()->error()...) and deletes it.
     *
     * @return array<string, mixed>
     */
    public function pull_flash(): array
    {
        $flash = is_array($_SESSION[self::FLASH] ?? null) ? $_SESSION[self::FLASH] : [];
        unset($_SESSION[self::FLASH]);

        $message = request::get_flash_message();

        if (is_array($message) && ($message['message'] ?? '') !== '') {
            $flash[(string) ($message['type'] ?? 'success')] = (string) $message['message'];
        }

        return $flash;
    }

    // Special props. A "partial reload" is when the page asks for only some props again.

    /** Sent only when the page asks for it in a partial reload. */
    public function optional(\Closure $callback): optional_prop
    {
        return new optional_prop($callback);
    }

    /** Loaded right after the page appears. Props of the same group come in one request. */
    public function defer(\Closure $callback, string $group = 'default'): defer_prop
    {
        return new defer_prop($callback, $group);
    }

    /** Always sent, even in a partial reload that did not ask for it. */
    public function always(mixed $value): always_prop
    {
        return new always_prop($value);
    }

    /** The browser adds the value to the end of what it already has, instead of replacing it. */
    public function merge(mixed $value): merge_prop
    {
        return new merge_prop($value);
    }

    /** Like merge(), but also joins the objects inside the value. */
    public function deep_merge(mixed $value): merge_prop
    {
        return (new merge_prop($value))->deep_merge();
    }

    // Root view

    /** @internal Used by response while it produces the HTML. */
    public function set_page(?array $page): void
    {
        $this->page = $page;
    }

    /**
     * The data of the first page (JSON) and the element where the app appears. Print it in the
     * root view with inertia_root():
     *
     *   <script data-page="app" type="application/json">{...}</script>
     *   <div id="app"></div>
     */
    public function root(string $id = 'app'): string
    {
        if ($this->page === null) {
            throw new \RuntimeException('inertia_root() só pode ser usado na root view do Inertia.');
        }

        // JSON_HEX_TAG writes < and > as \u003C and \u003E, so the data cannot close the <script> tag.
        $json = json_encode(
            response::encode_page($this->page),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP
            | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
        );
        $id = htmlspecialchars($id, ENT_QUOTES, 'UTF-8');
        $boot = htmlspecialchars(
            json_encode(js_routes::page(), self::JSON_BOOT),
            ENT_QUOTES,
            'UTF-8'
        );

        return '<script data-page="' . $id . '" type="application/json">' . $json . '</script>' . "\n"
            . '<div id="' . $id . '" data-mucrm="' . $boot . '"></div>';
    }
}
