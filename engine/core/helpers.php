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
    /** URL absoluta dentro do site: base_url('loja') → https://site.com/loja. */
    function base_url(string $path = ''): string
    {
        $base = rtrim(url_manager::get_base_url(), '/');
        $path = ltrim(str_replace('\\', '/', $path), '/');

        return $path === '' ? $base . '/' : $base . '/' . $path;
    }
}

if (!function_exists('base_path')) {
    /** Caminho absoluto dentro da raiz do projeto: base_path('storage/logs'). */
    function base_path(string $path = ''): string
    {
        return mucrm_kernel::base_path($path);
    }
}

if (!function_exists('app_path')) {
    /** Caminho absoluto dentro de app/. */
    function app_path(string $path = ''): string
    {
        return base_path('app/' . ltrim(str_replace('\\', '/', $path), '/'));
    }
}

if (!function_exists('public_path')) {
    /** Caminho absoluto dentro de public/. */
    function public_path(string $path = ''): string
    {
        $basePath = base_path('public');

        return $basePath . ($path ? DIRECTORY_SEPARATOR . ltrim(str_replace(['\\'], '/', $path), '/') : '');
    }
}

if (!function_exists('safe_public_path')) {
    /**
     * Caminho absoluto dentro de public/, validado contra caminhos absolutos e '..'.
     *
     * @param string $path        Caminho relativo a public.
     * @param bool   $asDirectory O caminho é uma pasta (false: é um arquivo).
     * @param bool   $createDir   Cria a pasta (ou a pasta do arquivo) se não existir.
     * @throws InvalidArgumentException Se o caminho for inválido ou sair de public/.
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
     * Nome completo da classe declarada no arquivo (namespace + classe), lido sem
     * incluir o arquivo.
     *
     * @return string|null null se o arquivo não tiver namespace e classe.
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

// ─── Configuração ────────────────────────────────────────────────────────────

if (!function_exists('config')) {
    /**
     * Lê uma configuração pela notação de ponto: config('system.environment').
     * Sem chave, devolve todas as configurações.
     */
    function config(?string $key = null, mixed $default = null): mixed
    {
        return mucrm_config::get($key, $default);
    }
}

// ─── Requisição e resposta ───────────────────────────────────────────────────

if (!function_exists('request')) {
    /**
     * Requisição atual (support\request). Com chave, devolve o valor do campo enviado.
     *
     *   request('email');
     *   request()->validate([...]);
     */
    function request(?string $key = null, mixed $default = null)
    {
        static $instance = null;

        if ($instance === null) {
            $instance = new request();
        }

        if ($key !== null) {
            return $instance->input($key, $default);
        }

        return $instance;
    }
}

if (!function_exists('req')) {
    /** Atalho de request(). */
    function req(?string $key = null, mixed $default = null)
    {
        return request($key, $default);
    }
}

if (!function_exists('res')) {
    /** Novo responder para montar a resposta: res()->to('/'), res()->json([...]). */
    function res(): responder
    {
        return new responder();
    }
}

if (!function_exists('json')) {
    /**
     * Responde JSON e encerra a requisição.
     *
     * @param array<string, mixed> $data   Dados da resposta.
     * @param int                  $status Status HTTP.
     */
    function json(array $data, int $status = 200): never
    {
        request()->json($data, $status);
    }
}

// ─── Autenticação ────────────────────────────────────────────────────────────

if (!function_exists('logged')) {
    /** Indica se há usuário logado no guard. */
    function logged(string $guard = 'user'): bool
    {
        return mucrm_auth::check($guard);
    }
}

if (!function_exists('account')) {
    /** Usuário logado no guard, ou null. */
    function account(string $guard = 'user'): ?object
    {
        return mucrm_auth::user($guard);
    }
}

if (!function_exists('auth')) {
    /**
     * Usuário logado no guard, ou null.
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
    /** Indica se há usuário logado no guard (mesmo que logged()). */
    function auth_check(string $guard = 'user'): bool
    {
        return mucrm_auth::check($guard);
    }
}

if (!function_exists('storage_url')) {
    /**
     * URL pública de um arquivo do storage (caminho salvo no banco). null/'' devolve ''.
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
     * O usuário logado tem a permissão? As permissões ficam em app/permissions.php.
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
     * O contrário de can().
     *
     *   if (cannot('product.delete', $product)) abort(403);
     */
    function cannot(string $ability, mixed ...$arguments): bool
    {
        return !\MUCRM\engine\auth\permissions::allows($ability, ...$arguments);
    }
}

// ─── Validação e escape ──────────────────────────────────────────────────────

if (!function_exists('e')) {
    /** Escapa um valor para HTML (null vira ''). */
    function e(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('error')) {
    /** Primeira mensagem de erro de validação do campo (ou a primeira de todas, sem campo). */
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
    /** Valor enviado anteriormente no campo, para preencher o formulário após um erro. */
    function old(string $field, mixed $default = ''): mixed
    {
        return $_SESSION['__old_post'][$field] ?? $default;
    }
}

if (!function_exists('flash_message')) {
    /**
     * Retorna a mensagem flash da sessão (sucesso/erro/aviso) ou null.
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
     * Lê e consome um flash data genérico (request::with / session::flash).
     */
    function flash(string $key, mixed $default = null): mixed
    {
        $value = session::flash($key);

        return $value !== null ? $value : $default;
    }
}

// ─── Sessão e CSRF ───────────────────────────────────────────────────────────

if (!function_exists('session')) {
    /**
     * Com chave: o valor da sessão. Sem chave: objeto com get, set, has, forget,
     * token, regenerate e destroy (atalhos de support\session).
     */
    function session(?string $key = null, mixed $default = null): mixed
    {
        if ($key !== null) {
            return session::get($key, $default);
        }

        // Atalhos de support\session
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
    /** Token CSRF da sessão. */
    function csrf_token(): string
    {
        return session::token();
    }
}

if (!function_exists('csrf')) {
    /** Campo hidden _token para formulários. */
    function csrf(): string
    {
        return '<input type="hidden" name="_token" value="' . e(csrf_token()) . '">';
    }
}

if (!function_exists('method')) {
    /** Campo hidden _method, para enviar PUT, PATCH ou DELETE por formulário. */
    function method(string $verb): string
    {
        return '<input type="hidden" name="_method" value="' . e(strtoupper($verb)) . '">';
    }
}

// ─── Views ───────────────────────────────────────────────────────────────────

if (!function_exists('layout')) {
    /**
     * Define o layout da view atual (chame dentro da view, como o @extends do Blade).
     * As variáveis passadas aqui chegam ao layout.
     *
     *   <?php layout('_layouts.app', ['menu' => 'blog']); ?>
     *
     * @param string               $name Nome do layout (ex.: '_layouts.app').
     * @param array<string, mixed> $data Variáveis extras do layout.
     */
    function layout(string $name, array $data = []): void
    {
        mucrm_view::layout($name, $data);
    }
}

if (!function_exists('view')) {
    /**
     * Renderiza uma view.
     *
     * Exemplos:
     *   view('boss')
     *   view('boss', '_layouts.app')
     *   view('boss', ['foo' => 1], '_layouts.app')
     *
     * @param string                      $path   Nome da view ('news.index').
     * @param array<string, mixed>|string $data   Dados da view, ou o layout se for string.
     * @param string|null                 $layout Layout que envolve a view.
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
     * Para a requisição e responde com a página de erro do código (errors.404, errors.403...),
     * a mesma de quando o erro vem do engine.
     *
     *   abort(404);   // ex.: produto que não existe
     *   abort(403);
     */
    function abort(int $code): never
    {
        mucrm_kernel::flush_output_buffers();
        \MUCRM\engine\http\status::send($code);

        echo mucrm_view::render_error($code);

        exit;
    }
}

// ─── Inertia e Vite ──────────────────────────────────────────────────────────

if (!function_exists('inertia')) {
    /**
     * Sem argumentos: o inertia\manager (share, defer, optional, location...).
     * Com componente: a resposta Inertia, que o handler devolve.
     *
     *   return inertia('users/Index', ['users' => user::all()]);
     *   return inertia('shop::admin/Index');        // página do módulo shop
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
    /** Visita completa para a URL (sai do Inertia: outro site, download...). */
    function inertia_location(string $url): never
    {
        \MUCRM\engine\inertia\manager::instance()->location($url);
    }
}

if (!function_exists('inertia_root')) {
    /** Na root view: o JSON da página (data-page) e o div onde o Inertia monta. */
    function inertia_root(string $id = 'app'): string
    {
        return \MUCRM\engine\inertia\manager::instance()->root($id);
    }
}

if (!function_exists('vite')) {
    /**
     * Tags das entradas do Vite: dev server (npm run dev) ou build (npm run build).
     *
     *   <?= vite() ?>   // entrada do tema ativo: themes/{tema}/vue/app.js ou react/app.jsx
     *
     * @param string|list<string>|null $entries Caminhos relativos à raiz do projeto; vazio = tema ativo.
     */
    function vite(string|array|null $entries = null): string
    {
        return \MUCRM\engine\support\vite::tags($entries);
    }
}

if (!function_exists('js_routes')) {
    /** Não imprime rotas. Mantido para root views antigas que ainda chamam js_routes(). */
    function js_routes(): string
    {
        return \MUCRM\engine\support\js_routes::script();
    }
}

if (!function_exists('stack_styles')) {
    /** Estilos acumulados por push_style() (use no <head> do layout). */
    function stack_styles(): string
    {
        return mucrm_view::stack('styles');
    }
}

if (!function_exists('stack_scripts')) {
    /** Scripts acumulados por push_script() (use antes de </body> no layout). */
    function stack_scripts(): string
    {
        return mucrm_view::stack('scripts');
    }
}

if (!function_exists('push_style')) {
    /** Acrescenta HTML à pilha de estilos. */
    function push_style(string $content): void
    {
        mucrm_view::push('styles', $content);
    }
}

if (!function_exists('push_script')) {
    /** Acrescenta HTML à pilha de scripts. */
    function push_script(string $content): void
    {
        mucrm_view::push('scripts', $content);
    }
}

if (!function_exists('plug_style')) {
    /**
     * Acrescenta à pilha de estilos o CSS de um módulo (app/modules/{módulo}/views/assets).
     *
     * @param string                $plugin Nome do módulo.
     * @param string                $path   Caminho dentro de views/assets.
     * @param array<string, string> $attrs  Atributos extras da tag <link>.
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
     * Acrescenta à pilha de scripts o JS de um módulo (app/modules/{módulo}/views/assets).
     *
     * @param string                $plugin Nome do módulo.
     * @param string                $path   Caminho dentro de views/assets.
     * @param array<string, string> $attrs  Atributos extras da tag <script>.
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

// ─── Rotas ───────────────────────────────────────────────────────────────────

if (!function_exists('to')) {
    /**
     * URL de uma rota nomeada como objeto to_url (permite to('shop')->is_route()).
     *
     * @param string               $name   Nome da rota.
     * @param array<string, mixed> $params Parâmetros da rota.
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
     * Apelido de to() já como string, mantido por compatibilidade com a 2.0. Use to().
     *
     * @param string               $name   Nome da rota.
     * @param array<string, mixed> $params Parâmetros da rota; os que sobram vão para a query string.
     */
    function route(string $name, array $params = []): string
    {
        return (string) to($name, $params);
    }
}

if (!function_exists('redirect')) {
    /** Redireciona para a URL e encerra a requisição. */
    function redirect(string $url, int $status = 302): never
    {
        $status = \MUCRM\engine\inertia\manager::redirect_status($url, $status);

        header('Location: ' . $url, true, $status);

        exit;
    }
}

// ─── Assets ──────────────────────────────────────────────────────────────────

if (!function_exists('asset')) {
    /** URL de um arquivo em public/: asset('images/logo.png'). */
    function asset(?string $path = null): string
    {
        return str::asset((string) $path);
    }
}

if (!function_exists('src')) {
    /** URL de um arquivo em public/ (mesmo que asset()). */
    function src(?string $path = null): string
    {
        return str::src((string) $path);
    }
}

if (!function_exists('resource')) {
    /** URL de um arquivo em public/assets/. */
    function resource(?string $path = null): string
    {
        return str::resource((string) $path);
    }
}

if (!function_exists('theme_src')) {
    /** URL de um arquivo em themes/{tema ativo}/assets/. */
    function theme_src(?string $path = null): string
    {
        return str::theme_src($path);
    }
}

if (!function_exists('theme_asset')) {
    /** Mesmo que theme_src(). */
    function theme_asset(?string $path = null): string
    {
        return theme_src($path);
    }
}

if (!function_exists('plugin_src')) {
    /** URL de um arquivo em app/modules/{módulo}/views/assets/. */
    function plugin_src(string $plugin, ?string $path = null): string
    {
        return str::plugin_src($plugin, $path);
    }
}

// ─── SEO ─────────────────────────────────────────────────────────────────────

if (!function_exists('title')) {
    /**
     * Título da página (definido por f_controller::title()), ou o nome do servidor
     * (app.server.name). Já escapado para HTML.
     */
    function title(?string $title = null): string
    {
        $title = $_SESSION['__page_title'] ?? $title;

        return htmlspecialchars($title ?: (string) config('app.server.name'), ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('description')) {
    /** Descrição da página (definida por f_controller::title()). Já escapada para HTML. */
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
     * Imagem de compartilhamento da página (definida por f_controller::title()), ou
     * images/og-default.jpg.
     */
    function image(?string $image = null): string
    {
        $image = $_SESSION['__page_image'] ?? $image;

        return $image ? htmlspecialchars($image, ENT_QUOTES, 'UTF-8') : asset('images/og-default.jpg');
    }
}

// ─── Módulos ─────────────────────────────────────────────────────────────────

if (!function_exists('plug')) {
    /**
     * Executa um método de handler de módulo: plug('post::web@index').
     *
     * @param string            $target Alvo no formato modulo::handler@metodo.
     * @param array<int, mixed> $args   Argumentos do método.
     */
    function plug(string $target, array $args = []): mixed
    {
        return str::plug($target, $args);
    }
}

if (!function_exists('module')) {
    /**
     * Executa uma ação de handler ('modulo@acao') ou renderiza uma view de módulo
     * ('modulo:pasta.view').
     *
     * @param string               $target Alvo.
     * @param array<string, mixed> $params Argumentos da ação ou variáveis da view.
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

// ─── Cache e collections ─────────────────────────────────────────────────────

if (!function_exists('cache')) {
    /**
     * Store de cache em arquivo: cache()->remember('chave', 10, fn () => ...).
     *
     * @param string|null $store Nome do store; padrão: 'default'.
     */
    function cache(?string $store = null): mucrm_cache_store
    {
        return cache_manager::store($store ?? 'default');
    }
}

if (!function_exists('flag')) {
    /**
     * Flag de recurso no container: ligado, desligado, ou fração estável por chave.
     *
     *   flag('checkout_v2');
     *   flag('novo_dashboard', $userId);
     *
     * Definição e override: app('flag')->define(...) / activate() / ratio().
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
    /** Cria uma collection: collect([1, 2, 3])->sum(...). */
    function collect(mixed $items = []): collection
    {
        return new collection($items);
    }
}

if (!function_exists('raw')) {
    /**
     * Expressão SQL bruta (atalho para DB::raw()).
     *
     * @param string $expression
     * @return \MUCRM\engine\eloquent\query\expression
     */
    function raw(string $expression): \MUCRM\engine\eloquent\query\expression
    {
        return new \MUCRM\engine\eloquent\query\expression($expression);
    }
}

// ─── Data e hora ─────────────────────────────────────────────────────────────
// date() e time() são nativas do PHP: use format_date() e current_time().

if (!function_exists('now')) {
    /**
     * Data/hora atual como instância fluente de time.
     * Ex.: now()->add_days(7), now()->sub_hours(2), now()->format('d/m/Y H:i')
     */
    function now(\DateTimeZone|string|null $timezone = null): mucrm_time
    {
        return mucrm_time::now(is_string($timezone) ? new \DateTimeZone($timezone) : $timezone);
    }
}

if (!function_exists('today')) {
    /** Hoje às 00:00:00. */
    function today(\DateTimeZone|string|null $timezone = null): mucrm_time
    {
        return now($timezone)->start_of_day();
    }
}

if (!function_exists('yesterday')) {
    /** Ontem às 00:00:00. */
    function yesterday(\DateTimeZone|string|null $timezone = null): mucrm_time
    {
        return today($timezone)->sub_days(1);
    }
}

if (!function_exists('tomorrow')) {
    /** Amanhã às 00:00:00. */
    function tomorrow(\DateTimeZone|string|null $timezone = null): mucrm_time
    {
        return today($timezone)->add_days(1);
    }
}

if (!function_exists('carbon')) {
    /**
     * Converte um valor em instância de time (o "carbon" da MUCRM).
     * Aceita null (agora), string, timestamp (int) ou DateTimeInterface.
     * Retorna null quando o valor não é uma data válida.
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
    /** Unix timestamp de agora ou do valor informado (null se inválido). */
    function timestamp(mixed $value = null): ?int
    {
        return carbon($value)?->getTimestamp();
    }
}

if (!function_exists('diff_for_humans')) {
    /** Diferença amigável até agora: "há 2 dias", "em 3 horas", "ontem". Vazio se inválido. */
    function diff_for_humans(mixed $value): string
    {
        return carbon($value)?->diff_for_humans() ?? '';
    }
}

if (!function_exists('format_date')) {
    /** Formata uma data (padrão d/m/Y). Vazio se o valor for inválido. */
    function format_date(mixed $value = null, string $format = 'd/m/Y'): string
    {
        return carbon($value)?->format($format) ?? '';
    }
}

if (!function_exists('current_time')) {
    /** Hora atual formatada (padrão H:i:s). */
    function current_time(string $format = 'H:i:s'): string
    {
        return now()->format($format);
    }
}

// ─── Textos ──────────────────────────────────────────────────────────────────

if (!function_exists('str')) {
    /**
     * Sem argumento: acesso à classe str (str()->uuid()).
     * Com texto: wrapper fluente (str('Nome Item')->slug()->to_string()).
     */
    function str(?string $value = null): str|stringable
    {
        return $value === null ? new str() : new stringable($value);
    }
}

if (!function_exists('slug')) {
    /** Slug: "Espada Lendária" → "espada-lendaria". */
    function slug(string $value, string $divider = '-'): string
    {
        return str::slugfy($value, $divider);
    }
}

if (!function_exists('camel')) {
    /** camelCase: "nome do item" → "nomeDoItem". */
    function camel(string $value): string
    {
        return str::camel($value);
    }
}

if (!function_exists('snake')) {
    /** snake_case: "NomeDoItem" → "nome_do_item". */
    function snake(string $value, string $delimiter = '_'): string
    {
        return str::snake($value, $delimiter);
    }
}

if (!function_exists('studly')) {
    /** StudlyCase: "nome_do_item" → "NomeDoItem". */
    function studly(string $value): string
    {
        return str::studly($value);
    }
}

if (!function_exists('kebab')) {
    /** kebab-case: "NomeDoItem" → "nome-do-item". */
    function kebab(string $value): string
    {
        return str::kebab($value);
    }
}

if (!function_exists('limit')) {
    /** Limita caracteres (multibyte-safe). */
    function limit(?string $value, int $limit = 100, string $end = '...'): string
    {
        return str::limit((string) $value, $limit, $end);
    }
}

if (!function_exists('excerpt')) {
    /** Resumo em texto puro (remove HTML) sem quebrar palavras. */
    function excerpt(?string $value, int $length = 160, string $end = '...'): string
    {
        return str::excerpt($value, $length, $end);
    }
}

if (!function_exists('words')) {
    /** Limita a quantidade de palavras. */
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
    /** ULID (26 caracteres, ordenável pelo tempo). */
    function ulid(): string
    {
        return str::ulid();
    }
}

// ─── Arrays (notação de ponto: "a.b.c") ─────────────────────────────────────

if (!function_exists('array_get')) {
    /** Lê um valor de array ou objeto pela notação de ponto: array_get($data, 'user.name'). */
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
    /** Define um valor por notação de ponto (altera o array por referência e o retorna). */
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
    /** true se TODAS as chaves (notação de ponto) existirem. */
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
    /** Remove as chaves informadas (aceita notação de ponto). */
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
    /** Mantém apenas as chaves informadas (primeiro nível). */
    function array_only(array $array, string|int|array $keys): array
    {
        return array_intersect_key($array, array_flip((array) $keys));
    }
}

if (!function_exists('array_flatten')) {
    /** Achata arrays aninhados em uma lista (opcionalmente até $depth níveis). */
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

// array_first()/array_last() são nativas no PHP 8.5+ (e chegam antes pelo
// symfony/polyfill-php85). Aqui, a mesma assinatura para o PHP 8.1 a 8.4, para o resultado
// ser igual em qualquer versão. Para filtrar com callback: collect($itens)->first(fn ...).
if (!function_exists('array_first')) {
    /** Primeiro valor do array, ou null se ele estiver vazio. */
    function array_first(array $array): mixed
    {
        return $array === [] ? null : $array[array_key_first($array)];
    }
}

if (!function_exists('array_last')) {
    /** Último valor do array, ou null se ele estiver vazio. */
    function array_last(array $array): mixed
    {
        return $array === [] ? null : $array[array_key_last($array)];
    }
}

// ─── Aplicação e ambiente ───────────────────────────────────────────────────

if (!function_exists('app')) {
    /**
     * Sem argumento: o core\container. Com id: o serviço registrado nele.
     * Ex.: app('report'), app()->has('report')
     *
     * Os serviços do boot (db, router, auth.*) ficam em eloquent\container, não neste.
     */
    function app(?string $id = null): mixed
    {
        return $id === null ? new mucrm_container() : mucrm_container::get($id);
    }
}

if (!function_exists('storage_path')) {
    /** Caminho absoluto dentro de storage/. */
    function storage_path(string $path = ''): string
    {
        return base_path('storage' . ($path !== '' ? '/' . ltrim(str_replace('\\', '/', $path), '/') : ''));
    }
}

if (!function_exists('resource_path')) {
    /** Caminho absoluto dentro de resources/. */
    function resource_path(string $path = ''): string
    {
        return base_path('resources' . ($path !== '' ? '/' . ltrim(str_replace('\\', '/', $path), '/') : ''));
    }
}

if (!function_exists('is_local')) {
    /** config('system.environment') igual a "local". */
    function is_local(): bool
    {
        return strtolower((string) config('system.environment', 'local')) === 'local';
    }
}

if (!function_exists('is_production')) {
    /** config('system.environment') igual a "production". */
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

// ─── URL atual e anterior ────────────────────────────────────────────────────

if (!function_exists('current_url')) {
    /** URL atual sem query string (respeita system.url). */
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
     * URL anterior (Referer) somente se for do mesmo host; caso contrário o fallback
     * (ou a URL base). Mesma regra de segurança do request->back().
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

if (!function_exists('query_string')) {
    /**
     * Query string atual (sem "?"), opcionalmente mesclada.
     * Valores null em $merge removem a chave. Ex.: query_string(['page' => 2])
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

// ─── Segurança ───────────────────────────────────────────────────────────────

if (!function_exists('bcrypt')) {
    /** Hash de senha (mesmo algoritmo de hash::make). */
    function bcrypt(string $value, array $options = []): string
    {
        return mucrm_hash::make($value, $options);
    }
}

if (!function_exists('hash_check')) {
    /** Confere a senha com o hash (hash vazio ou null devolve false). */
    function hash_check(string $value, ?string $hashed): bool
    {
        return $hashed !== null && $hashed !== '' && mucrm_hash::check($value, $hashed);
    }
}

if (!function_exists('encrypt')) {
    /** Criptografa qualquer valor serializável (crypt::encrypt). */
    function encrypt(mixed $value): string
    {
        return mucrm_crypt::encrypt($value);
    }
}

if (!function_exists('decrypt')) {
    /** Descriptografa um payload gerado por encrypt(). */
    function decrypt(string $payload): mixed
    {
        return mucrm_crypt::decrypt($payload);
    }
}

if (!function_exists('csrf_field')) {
    /** Campo hidden com o token CSRF (mesmo que csrf()). */
    function csrf_field(): string
    {
        return csrf();
    }
}

if (!function_exists('random')) {
    /** String aleatória alfanumérica segura. */
    function random(int $length = 16): string
    {
        return str::random($length);
    }
}

// ─── Entrada da requisição ───────────────────────────────────────────────────

if (!function_exists('input')) {
    /** Valor do input da requisição (aceita notação de ponto) ou todos os dados. */
    function input(?string $key = null, mixed $default = null): mixed
    {
        return $key === null ? request()->all() : request()->input($key, $default);
    }
}

if (!function_exists('cookie')) {
    /** Lê um cookie da requisição (ou todos, sem chave). */
    function cookie(?string $key = null, mixed $default = null): mixed
    {
        if ($key === null) {
            return $_COOKIE;
        }

        return $_COOKIE[$key] ?? $default;
    }
}

// ─── Utilitários ─────────────────────────────────────────────────────────────

if (!function_exists('value')) {
    /** Retorna o valor, executando-o antes quando for Closure. */
    function value(mixed $value, mixed ...$args): mixed
    {
        return $value instanceof \Closure ? $value(...$args) : $value;
    }
}

if (!function_exists('blank')) {
    /** true para null, string vazia/espaços, array vazio e Countable vazio. 0 e false NÃO são blank. */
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
    /** Indica se o valor está preenchido (o contrário de blank()). */
    function filled(mixed $value): bool
    {
        return !blank($value);
    }
}

if (!function_exists('filled_any')) {
    /** true se ao menos um valor estiver preenchido. */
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
    /** true se todos os valores estiverem preenchidos (false sem argumentos). */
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
     * Acesso null-safe: optional($user)->name. Com callback, executa só se não for null.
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
    /** Executa o callback com o valor e devolve o próprio valor. */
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
     * Monta a string de classes CSS.
     * Ex.: class_names('btn', ['btn-primary' => $ativo, 'hidden' => false]) gera "btn btn-primary"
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

// ─── Debug e logs ────────────────────────────────────────────────────────────
// dump() e dd() vêm do symfony/var-dumper (já instalado); os fallbacks abaixo
// só são usados se o pacote não estiver presente.

if (!function_exists('dump')) {
    /**
     * Mostra os valores com var_dump() (fallback, sem symfony/var-dumper).
     *
     * @return mixed O primeiro valor.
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
    /** Mostra os valores e encerra o script (fallback, sem symfony/var-dumper). */
    function dd(mixed ...$values): never
    {
        dump(...$values);

        exit(1);
    }
}

if (!function_exists('request_id')) {
    /** ID do ciclo atual (requisição ou job). Null fora do contexto. */
    function request_id(): ?string
    {
        return mucrm_request_context::id();
    }
}

if (!function_exists('__')) {
    /**
     * Traduz a chave do catálogo do motor (ou de lang/ no app).
     *
     *   __('validation.required', ['attribute' => 'E-mail']);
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
     * Alias de __().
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
     * Traduz com plural (:count e segmentos separados por |).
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
     * Sem mensagem: retorna o writer do canal padrão (logger()->error('...')).
     * Com mensagem: grava no nível informado (padrão "debug").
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
    /** Grava uma mensagem no log com nível info. */
    function info(string $message, array $context = []): void
    {
        mucrm_log::info($message, $context);
    }
}

if (!function_exists('report')) {
    /** Registra uma exceção (ou mensagem) no log de erros sem interromper a execução. */
    function report(\Throwable|string $exception, array $context = []): void
    {
        if (is_string($exception)) {
            mucrm_log::error($exception, $context);

            return;
        }

        mucrm_log::error($exception->getMessage(), array_merge([
            'exception' => get_class($exception),
            'file'      => $exception->getFile(),
            'line'      => $exception->getLine(),
        ], $context));
    }
}

if (!function_exists('ray')) {
    /**
     * Integração opcional com o Ray (spatie/ray). Sem o pacote, não faz nada.
     */
    function ray(mixed ...$values): mixed
    {
        if (class_exists(\Spatie\Ray\Ray::class)) {
            return (new \Spatie\Ray\Ray())->send(...$values);
        }

        return null;
    }
}

// ─── Helpers do projeto (bootstrap/helpers.php) ──────────────────────────────

$helpers_path_bootstrap = base_path('bootstrap/helpers.php');

if (is_file($helpers_path_bootstrap)) {
    require_once $helpers_path_bootstrap;
}
