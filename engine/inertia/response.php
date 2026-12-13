<?php

namespace MUCRM\engine\inertia;

use MUCRM\engine\http\responsable;
use MUCRM\engine\inertia\props\{always_prop, defer_prop, ignore_first_load, prop};
use MUCRM\engine\template\view;

/**
 * Página Inertia: monta o objeto de página do protocolo e envia HTML (primeira
 * visita) ou JSON (visitas com X-Inertia).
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

    /** @param array<string, mixed> $props */
    public function __construct(
        private manager $manager,
        private string $component,
        private array $props,
        private string $root_view,
    ) {
    }

    /**
     * Acrescenta props à página.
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
     * Variáveis da root view (não vão para o JavaScript).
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

    public function root_view(string $view): self
    {
        $this->root_view = $view;

        return $this;
    }

    public function clear_history(): self
    {
        $this->clear_history = true;

        return $this;
    }

    public function encrypt_history(bool $encrypt = true): self
    {
        $this->encrypt_history = $encrypt;

        return $this;
    }

    public function component(): string
    {
        return $this->component;
    }

    /**
     * Objeto de página do protocolo Inertia para a requisição.
     *
     * @param array<string, mixed>|null $server Padrão: $_SERVER.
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
            'version'        => $this->manager->get_version(),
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

    public function send(): void
    {
        // Assets novos desde que o cliente carregou: ele recarrega a página inteira.
        if ($this->manager->version_conflict()) {
            $this->manager->location(manager::full_url());
        }

        $page = $this->to_page();

        if (!\MUCRM\engine\http\headers::sent()) {
            \MUCRM\engine\http\status::send(200);
            \MUCRM\engine\http\headers::set('Vary: X-Inertia');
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
     * props e flash vazios viram {} no JSON (o cliente espera objetos).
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

        try {
            return view::render($this->root_view, array_merge($this->view_data, ['page' => $page]));
        } finally {
            $this->manager->set_page(null);
        }
    }

    /** @param array<string, mixed> $server */
    private function is_partial(array $server): bool
    {
        return manager::is_inertia_request($server)
            && self::header($server, 'X-Inertia-Partial-Component') === $this->component;
    }

    /**
     * @param array<string, mixed> $props
     * @param list<string>         $only
     * @param list<string>         $except
     * @return array<string, mixed>
     */
    private function filter_partial(array $props, array $only, array $except): array
    {
        $filtered = $only !== [] ? array_intersect_key($props, array_flip($only)) : $props;

        foreach ($except as $key) {
            unset($filtered[$key]);
        }

        foreach ($props as $key => $value) {
            if ($value instanceof always_prop) {
                $filtered[$key] = $value;
            }
        }

        return $filtered;
    }

    /**
     * deferredProps: { grupo: [props] }.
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
     * mergeProps e deepMergeProps; X-Inertia-Reset tira a prop da mescla.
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
     * Executa closures e props especiais, também dentro de arrays.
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
     * Com X-Inertia-Error-Bag, os erros vão dentro do nome do bag
     * (useForm('login', {...}) → errors.login.email).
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
