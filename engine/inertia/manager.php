<?php

namespace MUCRM\engine\inertia;

use MUCRM\engine\inertia\props\{always_prop, defer_prop, merge_prop, optional_prop};
use MUCRM\engine\support\{js_routes, request, url_manager, vite};

/**
 * Inertia no lado do servidor: props compartilhadas, versão dos assets,
 * root view e criação das respostas.
 *
 *   return inertia('users/Index', ['users' => user::all()]);
 *
 * Nada precisa ser registrado: toda página já recebe errors, auth (um item por
 * guard logado, ex.: auth.user e auth.admin) e app.name. O que o app manda para
 * toda página fica em config/inertia.php, na chave 'shared':
 *
 *   'shared' => [
 *       'store' => fn () => ['name' => config('app.server.name')],
 *       'menu'  => fn () => category::menu(),
 *   ],
 *
 * Um módulo, handler ou middleware também pode compartilhar na hora:
 *
 *   inertia()->share('cart', fn () => cart::summary());
 *   inertia()->share('auth.permissions', fn () => auth('admin')?->permissions());
 *
 * Sem configuração: root view "app" e versão pelo hash do manifest.json.
 */
final class manager
{
    private const CLEAR_HISTORY = '__inertia_clear_history';

    private const FLASH = '__inertia_flash';

    private static ?self $instance = null;

    /** @var array<string, mixed> */
    private array $shared = [];

    /** @var array<string, true> Props padrão removidas com forget(). */
    private array $forgotten = [];

    private ?string $root_view = null;

    private \Closure|string|null $version = null;

    /** @var array<string, mixed>|null Página da resposta HTML em renderização. */
    private ?array $page = null;

    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    /** Descarta o estado (props, versão, root view). Usado entre testes. */
    public static function flush(): void
    {
        self::$instance = null;
    }

    // ─── Requisição ──────────────────────────────────────────────────────────

    /** A requisição veio do cliente Inertia (cabeçalho X-Inertia). */
    public static function is_inertia_request(?array $server = null): bool
    {
        $server ??= $_SERVER;

        return strcasecmp((string) ($server['HTTP_X_INERTIA'] ?? ''), 'true') === 0;
    }

    /**
     * Status de um redirect numa visita Inertia. URL de outro host vira 409 +
     * X-Inertia-Location (o cliente faz window.location); 302 depois de
     * PUT/PATCH/DELETE vira 303, para o cliente seguir com GET.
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

    // ─── Configuração ────────────────────────────────────────────────────────

    /**
     * Props enviadas em toda resposta, de qualquer lugar do app. Closures só rodam
     * quando a prop entra na resposta (depois do handler). Chave com ponto entra
     * dentro de outra prop: share('auth.permissions', ...) vira auth.permissions.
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
     * Tira uma prop compartilhada, inclusive as padrão (errors, auth, app).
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
     * Uma prop compartilhada pelo app, ou todas sem chave (sem as padrão; veja shared_props()).
     */
    public function get_shared(?string $key = null, mixed $default = null): mixed
    {
        if ($key === null) {
            return $this->shared;
        }

        return array_key_exists($key, $this->shared) ? $this->shared[$key] : $default;
    }

    public function flush_shared(): self
    {
        $this->shared    = [];
        $this->forgotten = [];

        return $this;
    }

    /**
     * Props compartilhadas como a página recebe: as padrão, as do config/inertia.php
     * ('shared'), as de inertia()->share() por cima e as chaves com ponto dentro da
     * prop de cima.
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

    /** View .mucrm.php que monta o HTML da primeira visita (config inertia.root_view, padrão: app). */
    public function set_root_view(string $view): self
    {
        $this->root_view = $view;

        return $this;
    }

    public function get_root_view(): string
    {
        return $this->root_view ?? (string) (self::config('inertia.root_view') ?: 'app');
    }

    /**
     * Versão dos assets. Quando a do cliente é outra, a próxima visita recarrega a
     * página inteira. Padrão: config inertia.version ou, sem ela, o hash do manifest do Vite.
     */
    public function set_version(\Closure|string|null $version): self
    {
        $this->version = $version;

        return $this;
    }

    public function get_version(): string
    {
        $version = $this->version instanceof \Closure ? ($this->version)() : $this->version;

        $version ??= self::config('inertia.version');

        if ($version === null || $version === '') {
            $version = vite::manifest_hash();
        }

        // Com routes.except, a loja e o painel recebem listas de rotas diferentes. A lista
        // entra na versão: ao cruzar de uma área para a outra por um <Link>, a versão muda
        // e o navegador recarrega a página inteira, já com as rotas da área nova.
        $routes = js_routes::version_key();

        return $routes === '' ? (string) $version : $version . '-' . $routes;
    }

    /**
     * Numa visita Inertia por GET com versão de assets diferente, responde 409
     * para o cliente recarregar a página inteira (assets novos).
     *
     * @param array<string, mixed>|null $server Padrão: $_SERVER.
     */
    public function version_conflict(?array $server = null): bool
    {
        $server ??= $_SERVER;

        if (!self::is_inertia_request($server) || strtoupper((string) ($server['REQUEST_METHOD'] ?? 'GET')) !== 'GET') {
            return false;
        }

        return (string) ($server['HTTP_X_INERTIA_VERSION'] ?? '') !== $this->get_version();
    }

    /** URL completa da requisição (para o 409 de versão). */
    public static function full_url(?array $server = null): string
    {
        $server ??= $_SERVER;
        $base   = parse_url(url_manager::get_base_url());
        $scheme = $base['scheme'] ?? 'http';
        $host   = ($base['host'] ?? 'localhost') . (isset($base['port']) ? ':' . $base['port'] : '');

        return $scheme . '://' . $host . '/' . ltrim((string) ($server['REQUEST_URI'] ?? '/'), '/');
    }

    /**
     * Props que toda página recebe sem configuração.
     *
     * @return array<string, mixed>
     */
    private function defaults(): array
    {
        return [
            'errors' => $this->always(static fn () => self::validation_errors()),
            'auth'   => static fn () => self::auth_props(),
            'app'    => static fn () => ['name' => (string) (self::config('app.server.name') ?: 'MUCRM')],
            'can'    => static fn () => self::permission_props(),
        ];
    }

    /**
     * { 'admin.access': true, 'product.create': false, ... }: as permissões de
     * app/permissions.php que dependem só do usuário, já respondidas. As que recebem
     * um model (product.edit, $product) ficam fora: mande-as junto do item.
     *
     * @return array<string, bool>|\stdClass
     */
    private static function permission_props(): array|\stdClass
    {
        $can = \MUCRM\engine\auth\permissions::for_current_user();

        return $can === [] ? new \stdClass() : $can;
    }

    /**
     * Erros de validação da sessão: uma mensagem por campo.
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
     * { user: {id, name} | null, admin: {...}, ... }: um item por guard logado.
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
     * 'auth.admin' => x entra em auth: ['admin' => x]. Se auth também existe, os dois
     * se juntam (a de baixo é resolvida só quando a prop vai na resposta).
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

    // ─── Respostas ───────────────────────────────────────────────────────────

    /**
     * Resposta Inertia: HTML na primeira visita, JSON nas seguintes.
     *
     * @param string               $component Página, relativa a pages/ ('users/Index')
     *                                        ou de módulo ('shop::admin/Index').
     * @param array<string, mixed> $props
     */
    public function render(string $component, array $props = []): response
    {
        return new response($this, $component, $props, $this->get_root_view());
    }

    /**
     * Visita completa (window.location) para a URL: necessária para sair do
     * Inertia (outro site, download, página sem Inertia). Sem Inertia, é um redirect comum.
     */
    public function location(string $url): never
    {
        if (!headers_sent()) {
            if (self::is_inertia_request()) {
                \MUCRM\engine\http\status::send(409);
                header('X-Inertia-Location: ' . $url);
            } else {
                header('Location: ' . $url, true, 302);
            }
        }

        exit;
    }

    /** A próxima página enviada limpa o histórico criptografado do navegador. */
    public function clear_history(): self
    {
        $_SESSION[self::CLEAR_HISTORY] = true;

        return $this;
    }

    /** Lê e consome o pedido de clear_history(). */
    public function pull_clear_history(): bool
    {
        $clear = !empty($_SESSION[self::CLEAR_HISTORY]);
        unset($_SESSION[self::CLEAR_HISTORY]);

        return $clear;
    }

    /**
     * Dado de uso único para a próxima página (page.flash no cliente). Não fica
     * no histórico do navegador, ao contrário das props.
     *
     *   inertia()->flash('toast', ['type' => 'success', 'text' => 'Salvo!']);
     *   res()->to('users.index');
     *
     * res()->success('Salvo!') também chega em page.flash, como { success: 'Salvo!' }.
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
     * Lê e consome os dados de flash (inertia()->flash() e res()->success()/error()/...).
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

    // ─── Props especiais ─────────────────────────────────────────────────────

    /** Só calculada num partial reload que a peça. */
    public function optional(\Closure $callback): optional_prop
    {
        return new optional_prop($callback);
    }

    /** Carregada logo depois da página aparecer; props do mesmo grupo vêm juntas. */
    public function defer(\Closure $callback, string $group = 'default'): defer_prop
    {
        return new defer_prop($callback, $group);
    }

    /** Enviada até em partial reloads que não a pediram. */
    public function always(mixed $value): always_prop
    {
        return new always_prop($value);
    }

    /** O cliente concatena o valor ao que já tem. */
    public function merge(mixed $value): merge_prop
    {
        return new merge_prop($value);
    }

    /** Como merge(), mesclando também objetos aninhados. */
    public function deep_merge(mixed $value): merge_prop
    {
        return (new merge_prop($value))->deep_merge();
    }

    // ─── Root view ───────────────────────────────────────────────────────────

    /** @internal Usado por response durante a renderização do HTML. */
    public function set_page(?array $page): void
    {
        $this->page = $page;
    }

    /**
     * Página inicial (JSON) e elemento onde o app monta. Imprima na root view
     * com inertia_root():
     *
     *   <script data-page="app" type="application/json">{...}</script>
     *   <div id="app"></div>
     */
    public function root(string $id = 'app'): string
    {
        if ($this->page === null) {
            throw new \RuntimeException('inertia_root() só pode ser usado na root view do Inertia.');
        }

        // JSON_HEX_TAG troca < e > por \u003C/\u003E: o JSON não fecha o <script>.
        $json = json_encode(
            response::encode_page($this->page),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP
            | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
        );
        $id = htmlspecialchars($id, ENT_QUOTES, 'UTF-8');

        return '<script data-page="' . $id . '" type="application/json">' . $json . '</script>' . "\n"
            . '<div id="' . $id . '"></div>';
    }
}
