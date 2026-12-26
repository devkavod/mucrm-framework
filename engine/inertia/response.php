<?php

namespace MUCRM\engine\inertia;

use MUCRM\engine\http\responsable;
use MUCRM\engine\inertia\props\{always_prop, defer_prop, ignore_first_load, prop};
use MUCRM\engine\support\{stack, vite};
use MUCRM\engine\template\view;

/**
 * An Inertia page: sends HTML on the first visit and JSON on the next ones (requests with the
 * X-Inertia header).
 *
 *   return inertia('users/Index', ['users' => $users])
 *       ->with('filters', $filters)
 *       ->with_view_data(['description' => '...']);
 */
final class response implements responsable
{
    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;

    /** @var array<string, mixed> */
    private array $view_data = [];

    private bool $clear_history = false;

    private ?bool $encrypt_history = null;

    /** Theme this page belongs to, when it is not the one in APP_THEME. */
    private ?string $theme = null;

    /** Main JavaScript file of that theme. */
    private ?string $entry = null;

    /** @param array<string, mixed> $props */
    public function __construct(
        private manager $manager,
        private string $component,
        private array $props,
        private string $root_view,
    ) {
    }

    /**
     * Adds props to the page.
     *
     * @param string|array<string, mixed> $key
     */
    public function with(string|array $key, mixed $value = null): self
    {
        if (is_array($key)) {
            $this->props = array_merge($this->props, $key);
        } else {
            $this->props[$key] = $value;
        }

        return $this;
    }

    /**
     * Variables for the root view (they do not go to JavaScript).
     *
     * @param string|array<string, mixed> $key
     */
    public function with_view_data(string|array $key, mixed $value = null): self
    {
        if (is_array($key)) {
            $this->view_data = array_merge($this->view_data, $key);
        } else {
            $this->view_data[$key] = $value;
        }

        return $this;
    }

    /** Uses another root view only for this page. */
    public function root_view(string $view): self
    {
        $this->root_view = $view;

        return $this;
    }

    /**
     * Opens the page with the JavaScript of another theme: 'dashboard' uses themes/dashboard/vue/app.js
     * (or react/app.jsx), and also themes/dashboard/app.mucrm.php when it exists.
     *
     * The handler's $layout already does this: 'dashboard._layouts.app' opens the dashboard theme.
     * The theme may use another stack: a panel in React and the site in Vue. Nothing changes when that
     * theme has no Vue or React, or when it is already the one in use.
     */
    public function theme(string $theme): self
    {
        $entry = vite::entry_of([$theme]) ?? stack::entry_in([$theme])[1] ?? null;
        $other = $entry !== null && $entry !== vite::entry_of(view::theme_stack());

        $this->theme = $other ? $theme : null;
        $this->entry = $other ? $entry : null;

        return $this;
    }

    /** Makes the browser delete the encrypted history when it receives this page. */
    public function clear_history(): self
    {
        $this->clear_history = true;

        return $this;
    }

    /** Keeps this page encrypted in the browser history, so it cannot be read after the logout. */
    public function encrypt_history(bool $encrypt = true): self
    {
        $this->encrypt_history = $encrypt;

        return $this;
    }

    /** Name of the page ('users/Index'). */
    public function component(): string
    {
        return $this->component;
    }

    /**
     * The page data in the format the Inertia browser code expects.
     *
     * @param array<string, mixed>|null $server Defaults to $_SERVER.
     * @return array<string, mixed>
     */
    public function to_page(?array $server = null): array
    {
        $server  = $server ?? $_SERVER;
        $shared  = $this->manager->shared_props();
        $props   = array_merge($shared, $this->props);
        $partial = $this->is_partial($server);
        $only    = $partial ? self::header_list($server, 'X-Inertia-Partial-Data') : [];
        $except  = $partial ? self::header_list($server, 'X-Inertia-Partial-Except') : [];

        $page = [
            'component'      => $this->component,
            'props'          => [],
            'url'            => self::request_uri($server),
            'version'        => $this->version(),
            'clearHistory'   => $this->clear_history || $this->manager->pull_clear_history(),
            'encryptHistory' => $this->encrypt_history ?? false,
            'flash'          => $this->manager->pull_flash(),
            'sharedProps'    => array_values(array_map('strval', array_keys($shared))),
        ];

        $page += $this->merge_props($props, self::header_list($server, 'X-Inertia-Reset'), $only, $except);

        if (!$partial) {
            $deferred = $this->deferred_props($props);

            if ($deferred !== []) {
                $page['deferredProps'] = $deferred;
            }
        }

        $props = $partial
            ? $this->filter_partial($props, $only, $except)
            : array_filter($props, static fn ($value) => !$value instanceof ignore_first_load);

        $page['props'] = $this->error_bag($this->resolve($props), $server);

        return $page;
    }

    /** Sends the page, as HTML or as JSON. */
    public function send(): void
    {
        // The build files changed after the browser loaded the page, or the page is from another theme,
        // with other JavaScript: the browser reloads the whole page.
        if ($this->manager->version_conflict(null, $this->version())) {
            $this->manager->location(manager::full_url());
        }

        $page = $this->to_page();

        if (!\MUCRM\engine\http\headers::sent()) {
            \MUCRM\engine\http\status::send(200);
            // Add to the Vary header (CORS may have written Vary: Origin) instead of replacing it.
            \MUCRM\engine\http\headers::set('Vary: X-Inertia', false);
        }

        if (manager::is_inertia_request()) {
            if (!\MUCRM\engine\http\headers::sent()) {
                \MUCRM\engine\http\headers::set('X-Inertia: true');
                \MUCRM\engine\http\headers::set('Content-Type: application/json; charset=UTF-8');
            }

            echo json_encode(self::encode_page($page), self::JSON_FLAGS);

            return;
        }

        if (!\MUCRM\engine\http\headers::sent()) {
            \MUCRM\engine\http\headers::set('Content-Type: text/html; charset=UTF-8');
        }

        echo $this->render_root_view($page);
    }

    /**
     * Empty props and flash become {} in the JSON, not [], because the browser expects objects.
     *
     * @param array<string, mixed> $page
     * @return array<string, mixed>
     */
    public static function encode_page(array $page): array
    {
        foreach (['props', 'flash'] as $key) {
            if (($page[$key] ?? null) === []) {
                $page[$key] = new \stdClass();
            }
        }

        return $page;
    }

    /** @param array<string, mixed> $page */
    private function render_root_view(array $page): string
    {
        $this->manager->set_page($page);
        vite::use_entry($this->entry);

        try {
            return view::render($this->root_view_file(), array_merge($this->view_data, ['page' => $page]));
        } finally {
            vite::use_entry(null);
            $this->manager->set_page(null);
        }
    }

    /** The root view: the one in the theme of this page, or the usual one when that theme has none. */
    private function root_view_file(): string
    {
        $file = base_path('themes/' . $this->theme . '/' . str_replace('.', '/', $this->root_view) . '.mucrm.php');

        return $this->theme !== null && is_file($file) ? $file : $this->root_view;
    }

    /** Version of the build files, plus the theme: each theme has its own JavaScript. */
    private function version(): string
    {
        $version = $this->manager->get_version();

        return $this->theme === null ? $version : $version . '-' . $this->theme;
    }

    /** Did the page ask for only some props? */
    private function is_partial(array $server): bool
    {
        return manager::is_inertia_request($server)
            && self::header($server, 'X-Inertia-Partial-Component') === $this->component;
    }

    /**
     * Keeps only the props the page asked for. A dot goes inside a prop: only 'auth.user' sends
     * { auth: { user } }, and except 'auth.user' sends auth without the user.
     *
     * @param array<string, mixed> $props
     * @param list<string>         $only
     * @param list<string>         $except
     * @return array<string, mixed>
     */
    private function filter_partial(array $props, array $only, array $except): array
    {
        $filtered = $only !== [] ? array_intersect_key($props, array_flip($only)) : $props;

        foreach ($only as $key) {
            $top = explode('.', $key)[0];

            // The whole prop was asked for, or there is no such prop.
            if ($top === $key || in_array($top, $only, true) || !array_key_exists($top, $props)) {
                continue;
            }

            $value = [$top => $this->resolve([$props[$top]])[0]];

            if (array_has($value, $key)) {
                array_set($filtered, $key, array_get($value, $key));
            }
        }

        foreach ($except as $key) {
            $top = explode('.', $key)[0];

            if ($top !== $key && array_key_exists($top, $filtered)) {
                $filtered[$top] = $this->resolve([$filtered[$top]])[0];
            }

            $filtered = array_except($filtered, $key);
        }

        foreach ($props as $key => $value) {
            if ($value instanceof always_prop) {
                $filtered[$key] = $value;
            }
        }

        return $filtered;
    }

    /**
     * Names of the props to load after the page appears: { group: [props] }.
     *
     * @param array<string, mixed> $props
     * @return array<string, list<string>>
     */
    private function deferred_props(array $props): array
    {
        $groups = [];

        foreach ($props as $key => $value) {
            if ($value instanceof defer_prop) {
                $groups[$value->group()][] = (string) $key;
            }
        }

        return $groups;
    }

    /**
     * Names of the props the browser adds to what it has (mergeProps and deepMergeProps). A name in
     * the X-Inertia-Reset header is replaced instead.
     *
     * @param array<string, mixed> $props
     * @param list<string>         $reset
     * @param list<string>         $only
     * @param list<string>         $except
     * @return array<string, list<string>>
     */
    private function merge_props(array $props, array $reset, array $only, array $except): array
    {
        $merge = [];
        $deep  = [];

        foreach ($props as $key => $value) {
            $key = (string) $key;

            if (!is_object($value) || !method_exists($value, 'should_merge') || !$value->should_merge()) {
                continue;
            }

            if (in_array($key, $reset, true) || ($only !== [] && !in_array($key, $only, true)) || in_array($key, $except, true)) {
                continue;
            }

            if ($value->should_deep_merge()) {
                $deep[] = $key;
            } else {
                $merge[] = $key;
            }
        }

        return array_filter(['mergeProps' => $merge, 'deepMergeProps' => $deep]);
    }

    /**
     * Runs the closures and special props, also inside arrays, and returns the final values.
     *
     * @param array<array-key, mixed> $props
     * @return array<array-key, mixed>
     */
    private function resolve(array $props): array
    {
        foreach ($props as $key => $value) {
            if ($value instanceof prop) {
                $value = $value->resolve();
            } elseif ($value instanceof \Closure) {
                $value = $value();
            }

            if (is_object($value) && !$value instanceof \JsonSerializable && method_exists($value, 'to_array')) {
                $value = $value->to_array();
            }

            if (is_array($value)) {
                $value = $this->resolve($value);
            }

            $props[$key] = $value;
        }

        return $props;
    }

    /**
     * With the X-Inertia-Error-Bag header, the errors go inside that name, so two forms on the same
     * page do not mix their errors (useForm('login', {...}) → errors.login.email).
     *
     * @param array<string, mixed> $props
     * @param array<string, mixed> $server
     * @return array<string, mixed>
     */
    private function error_bag(array $props, array $server): array
    {
        $bag    = self::header($server, 'X-Inertia-Error-Bag');
        $errors = $props['errors'] ?? null;

        if ($bag === '' || !is_array($errors) || $errors === []) {
            return $props;
        }

        $props['errors'] = [$bag => $errors];

        return $props;
    }

    /** @param array<string, mixed> $server */
    private static function request_uri(array $server): string
    {
        $uri = (string) ($server['REQUEST_URI'] ?? '/');

        return $uri !== '' ? $uri : '/';
    }

    /** @param array<string, mixed> $server */
    private static function header(array $server, string $name): string
    {
        return trim((string) ($server['HTTP_' . strtoupper(str_replace('-', '_', $name))] ?? ''));
    }

    /**
     * @param array<string, mixed> $server
     * @return list<string>
     */
    private static function header_list(array $server, string $name): array
    {
        $items = array_map('trim', explode(',', self::header($server, $name)));

        return array_values(array_filter($items, static fn (string $item) => $item !== ''));
    }

    private static function config(string $key, mixed $default): mixed
    {
        return function_exists('config') ? config($key, $default) : $default;
    }
}
