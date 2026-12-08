<?php

namespace MUCRM\engine\template;

/**
 * Renderização de views .mucrm.php, com layouts e pilhas de conteúdo.
 *
 *   view::render('news.index', ['news' => $news]);                  // sem layout
 *   view::render('news.index', ['news' => $news], '_layouts.app');  // com layout
 *
 * Uma view 'news.index' é procurada, nesta ordem, em: módulo (quando a view pertence a
 * um módulo: views/news/index.mucrm.php, depois views/php/news/index.mucrm.php),
 * themes/{tema ativo}/news/index.mucrm.php, themes/{tema ativo}/php/news/index.mucrm.php,
 * o mesmo no tema default, themes/... (pastas compartilhadas) e nas views internas do
 * engine (interval/views). As views .mucrm.php ficam na raiz do tema (e em views/ no módulo);
 * a pasta php/ é lida por compatibilidade com projetos criados nas versões 2.3 a 2.5.
 *
 * O layout recebe o HTML da view em $content.
 */
final class view
{
    /** Pasta lida por compatibilidade (2.3 a 2.5); as views ficam na raiz do tema e em views/ no módulo. */
    public const PHP_FOLDER = 'php';

    private static ?string $layoutPath = null;

    /** @var array<string, mixed> */
    private static array $layoutData = [];

    /** @var array<string, list<string>> */
    private static array $stacks = ['styles' => [], 'scripts' => []];

    private static ?string $contextModule = null;

    private static int $renderDepth = 0;

    /** Ligado quando a página de erro do tema falhou: errors.* vem só do engine. */
    private static bool $engineErrors = false;

    /**
     * Define o layout que envolve a view.
     *
     * Chamado dentro da view, como o @extends do Blade, envolve a própria view e vale mais
     * que o layout do handler. As variáveis passadas aqui chegam ao layout e valem mais que
     * as que a view recebeu:
     *
     *   <?php layout('errors.minimal', ['title' => 'Página não encontrada', 'code' => 404]); ?>
     *
     * Chamado fora de uma view, vale para a próxima renderização.
     *
     * @param string               $path Nome do layout (ex.: '_layouts.app').
     * @param array<string, mixed> $data Variáveis extras do layout.
     */
    public static function layout(string $path, array $data = []): void
    {
        self::$layoutPath = self::resolve_layout($path);
        self::$layoutData = $data;
    }

    /** Acrescenta conteúdo a uma pilha (ex.: 'styles', 'scripts') para o layout imprimir. */
    public static function push(string $stack, string $content): void
    {
        $content = trim($content);

        if ($content !== '') {
            self::$stacks[$stack][] = $content;
        }
    }

    /** Conteúdo acumulado na pilha, um item por linha. */
    public static function stack(string $name): string
    {
        return implode("\n", self::$stacks[$name] ?? []);
    }

    /** Esvazia as pilhas (feito automaticamente ao fim da renderização). */
    public static function flush_stacks(): void
    {
        self::$stacks = ['styles' => [], 'scripts' => []];
    }

    /**
     * Renderiza a view e devolve o HTML.
     *
     * @param string                           $view   Nome com pontos ('news.index') ou caminho do arquivo.
     * @param array<string, mixed>|string|null $data   Variáveis da view; uma string é tratada como $layout.
     * @param string|null                      $layout Layout que envolve a view.
     * @throws \RuntimeException Se a view ou o layout não forem encontrados.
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
            // layout() chamado antes de renderizar.
            $wrapLayout       = self::$layoutPath;
            $wrapData         = self::$layoutData;
            self::$layoutPath = null;
            self::$layoutData = [];
        }

        // Numa view incluída dentro de outra (ex.: view('_components.menu')), o layout que a
        // view de fora já declarou fica guardado: ele é dela, não desta.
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

            // layout() chamado dentro desta view: ele a envolve, no lugar do layout de fora.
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
     * Página de erro, como no Laravel:
     *
     * - a view errors.{código} (404, 500...); sem ela, errors.4xx ou errors.5xx;
     * - a do tema prevalece sobre a do engine (php mucrm publish:view errors.404, ou
     *   publish:view errors para copiar todas). As do engine usam o layout errors.minimal:
     *   publicar só ele muda o visual de todas;
     * - se a do tema falhar (ex.: o layout dela consulta o banco que caiu), usa as do engine;
     * - com debug ligado (config/system.php), o erro 500 mostra a tela de depuração do engine,
     *   com a mensagem, o arquivo e o stack trace;
     * - se tudo falhar, devolve um HTML simples.
     *
     * A view recebe $code, além de $data.
     *
     * @param int                  $code Código HTTP (403, 404, 405, 419, 500, 503...).
     * @param array<string, mixed> $data Variáveis da view (no 500: message, file, line, trace).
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
                // A view do tema falhou: tenta de novo só com as views do engine.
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

            // Os detalhes do erro só aparecem com debug ligado.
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
     * errors.{código} quando existe (no tema ou no engine); senão errors.4xx ou errors.5xx.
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
     * Aceita layouts.app e _layouts.app (e o equivalente em panels.admin.*).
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

        // A página de erro do tema falhou (render_error): errors.* só do engine, layout incluído.
        if (self::$engineErrors && preg_match('#^errors[./]#', $view) === 1) {
            return [self::interval_view_path($view)];
        }

        // Prefixo explícito de módulo: hall_fame.compact, shop.admin.index
        if ($slug = self::extract_module_slug($view)) {
            $relative = self::strip_module_prefix($view, $slug);
            self::push_module_view_candidates($push, $slug, $relative);
        }

        if (self::$contextModule !== null && !self::view_has_module_prefix($view)) {
            self::push_module_view_candidates($push, self::$contextModule, $view);
        }

        // Pastas compartilhadas na raiz de themes/ (mails, panels, gates, …)
        // — não vão dentro de themes/{tema}/
        if (self::is_shared_theme_view($view)) {
            $push(self::shared_theme_path($view));
            $push(self::interval_view_path($view));

            return array_values(array_unique($paths));
        }

        // A raiz do tema e, por compatibilidade (2.3 a 2.5), themes/{tema}/php/.
        foreach (self::theme_candidates() as $theme) {
            $push(self::theme_view_path($theme, $view));
            $push(self::theme_view_path($theme, self::PHP_FOLDER . '.' . $view));
        }

        $push(self::shared_theme_path($view));

        // Views internas da engine (pagination, errors, layout-default, …)
        $push(self::interval_view_path($view));

        if ($slug = self::module_from_including_file()) {
            self::push_module_view_candidates($push, $slug, $view);
        }

        return array_values(array_unique($paths));
    }

    /**
     * Pasta compartilhada na raiz de themes/ (mails, panels, gates, …).
     * Qualquer diretório em themes/{nome}/ que NÃO seja o tema ativo do config.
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

        // Tema ativo (system.theme) não conta como pasta compartilhada
        foreach (self::theme_candidates() as $theme) {
            if (strtolower($theme) === $first) {
                return false;
            }
        }

        return is_dir(self::project_path('themes/' . $first));
    }

    /**
     * @param callable(?string): void $push       Acrescenta um caminho candidato.
     * @param string                  $moduleSlug Módulo.
     * @param string                  $relative   View relativa ao módulo.
     */
    private static function push_module_view_candidates(callable $push, string $moduleSlug, string $relative): void
    {
        // A view do módulo no tema prevalece: themes/{tema}/modules/{modulo}/ e, por
        // compatibilidade (2.3 a 2.5), themes/{tema}/php/modules/{modulo}/.
        foreach (self::theme_candidates() as $theme) {
            foreach (['modules', self::PHP_FOLDER . '/modules'] as $folder) {
                if (self::theme_has_modules_override($theme, $folder)) {
                    $push(self::theme_module_path($theme, $folder, $moduleSlug, $relative));
                }
            }
        }

        // Senão, a do próprio módulo: app/modules/{modulo}/views/ e, por compatibilidade, views/php/.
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
     * Views fora do tema ativo: themes/panels/..., themes/gates/..., themes/mails/...
     */
    private static function shared_theme_path(string $view): string
    {
        return self::project_path('themes/' . str_replace('.', '/', $view) . '.mucrm.php');
    }

    /**
     * Views internas: {engine}/interval/views/pagination/default.mucrm.php, etc.
     *
     * Resolvidas a partir do próprio engine, que pode estar em app/engine (pasta)
     * ou em vendor/ (pacote Composer).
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
     * Caminho absoluto na raiz do projeto (themes/, storage/, …).
     * Preferência: base_path → MUCRM_ROOT → dirname(MUCRM_APP_PATH).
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
     * Tema público ativo e, se for outro, o default como fallback.
     * A mesma ordem usada para resolver views .mucrm.php.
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
