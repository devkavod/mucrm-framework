<?php

namespace MUCRM\engine\console;

use MUCRM\engine\core\{config, kernel};
use MUCRM\engine\support\stack;
use MUCRM\engine\template\view;

/**
 * Generator: decide onde nascem handlers, views e páginas e com que nome.
 *
 * A stack vem de config/system.php ('stack' => 'php' | 'vue' | 'react'); os comandos
 * nunca perguntam. Toda a conversão de nomes fica aqui:
 *
 *   pastas             snake_case      Admin/UserProfile → admin/
 *   handler            snake_case      user_profile_handler.php
 *   view (php)         snake_case      themes/{tema}/admin/user_profile.mucrm.php
 *   página (vue/react) PascalCase      themes/{tema}/vue/pages/admin/UserProfile.vue
 *
 * Com módulo, o handler vai para app/modules/{modulo}/handlers/, a view (php) para
 * app/modules/{modulo}/views/ e a página (vue/react) para app/modules/{modulo}/views/{stack}/.
 */
final class generator
{
    /** Carrega config/ quando o comando roda sem inicializar o engine. */
    public static function load_config(): void
    {
        if (config::get('system') === null) {
            config::load(kernel::base_path('config'));
        }
    }

    /** Stack do projeto (config system.stack ou deduzida do tema). */
    public static function stack(): string
    {
        self::load_config();

        return stack::current();
    }

    /** Tema ativo (system.theme). */
    public static function theme(): string
    {
        self::load_config();

        return view::theme_stack()[0];
    }

    /**
     * --module=blog → 'blog' (snake_case validado); sem a opção, null.
     */
    public static function module(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (!preg_match('/^[A-Za-z][A-Za-z0-9_\-]*$/', trim($value))) {
            throw new \InvalidArgumentException('Nome do módulo inválido: use letras, números e _ (ex.: blog, hall_fame).');
        }

        $module = scaffolding::snake($value);
        scaffolding::assert_identifier($module, 'Nome do módulo');

        return $module;
    }

    /** Pasta das migrations de um módulo: app/modules/{modulo}/migrations. */
    public static function migrations_path(string $module): string
    {
        return kernel::base_path("app/modules/{$module}/migrations");
    }

    /** @var array<string, array{0: string, 1: string}> tipo => [pasta no projeto, namespace] */
    private const PLACES = [
        'models'        => ['app/shared/models', 'MUCRM\\shared\\models'],
        'jobs'          => ['app/shared/jobs', 'MUCRM\\shared\\jobs'],
        'data'          => ['app/http/data', 'MUCRM\\http\\data'],
        'middlewares'   => ['app/http/middlewares', 'MUCRM\\http\\middlewares'],
        'seeders'       => ['database/seeders', 'MUCRM\\database\\seeders'],
        'commands'      => ['app/console/commands', 'MUCRM\\console\\commands'],
        'mailers'       => ['app/shared/mailers', 'MUCRM\\shared\\mailers'],
        'notifications' => ['app/shared/notifications', 'MUCRM\\shared\\notifications'],
    ];

    /**
     * Onde nasce uma classe de um tipo (models, jobs, data, middlewares, seeders, commands,
     * mailers, notifications): no projeto
     * ou, com módulo, em app/modules/{modulo}/{tipo}.
     *
     * @return array{path: string, namespace: string}
     */
    public static function place(string $kind, string $class, ?string $module = null): array
    {
        [$dir, $namespace] = self::PLACES[$kind] ?? throw new \InvalidArgumentException("Tipo desconhecido: {$kind}");

        if ($module !== null) {
            $dir       = "app/modules/{$module}/{$kind}";
            $namespace = "MUCRM\\modules\\{$module}\\{$kind}";
        }

        return ['path' => kernel::base_path("{$dir}/{$class}.php"), 'namespace' => $namespace];
    }

    /**
     * Handler: Admin/Dashboard → app/http/admin/dashboard_handler.php.
     *
     * @return array{path: string, namespace: string, class: string, page: string}
     *         page é o nome sem o sufixo, com as pastas (admin/Dashboard), para a view.
     */
    public static function handler(string $name, ?string $module = null): array
    {
        [$dirs, $base] = scaffolding::split_name($name, 'Nome do handler');

        $class = scaffolding::ensure_suffix(scaffolding::snake($base), 'handler');
        scaffolding::assert_identifier($class, 'Nome do handler');

        $page = preg_replace('/_handler$/', '', $class);

        if ($page === '' || $page === 'handler') {
            throw new \InvalidArgumentException('Nome do handler inválido: informe um nome (ex.: Home).');
        }

        $relative = $module === null
            ? array_merge(['app', 'http'], $dirs)
            : array_merge(['app', 'modules', $module, 'handlers'], $dirs);

        $namespace = $module === null
            ? array_merge(['MUCRM', 'http'], $dirs)
            : array_merge(['MUCRM', 'modules', $module, 'handlers'], $dirs);

        return [
            'path'      => kernel::base_path(implode('/', $relative) . '/' . $class . '.php'),
            'namespace' => implode('\\', $namespace),
            'class'     => $class,
            'page'      => implode('/', array_merge($dirs, [$page])),
        ];
    }

    /**
     * View (stack php) ou página Inertia (vue/react).
     *
     * @return array{path: string, name: string, stack: string, contents: string, legacy?: string|null}
     *         name: o que o handler passa para $this->view() ou inertia().
     *         legacy: o mesmo arquivo na pasta php/ (projetos 2.3 a 2.5); se existir, bloqueia.
     */
    public static function page(string $name, ?string $module, string $stack): array
    {
        [$dirs, $base] = scaffolding::split_name($name, 'Nome da página');

        foreach ($dirs as $dir) {
            scaffolding::assert_identifier($dir, 'Nome da pasta');
        }

        return $stack === stack::PHP
            ? self::php_view($dirs, $base, $module)
            : self::inertia_page($dirs, $base, $module, $stack);
    }

    /** Conteúdo do handler. */
    public static function handler_stub(array $handler, array $page): string
    {
        $namespace = $handler['namespace'];
        $class     = $handler['class'];
        $layout    = '';

        if ($page['stack'] === stack::PHP) {
            $title  = self::title($page['name']);
            $return = "return \$this->view('{$page['name']}', [])->title('{$title}');";

            // Handlers do painel (admin) usam o layout do painel, quando o projeto tem um.
            if (str_contains($namespace, '\\admin') && is_dir(kernel::base_path('themes/panels/admin/_layouts'))) {
                $layout = "\n    protected string \$layout = 'panels.admin._layouts.app';\n";
            }
        } else {
            $return = "return inertia('{$page['name']}', []);";
        }

        return <<<PHP
<?php

/**
 * Gerado pelo MUCRM Framework.
 * Em caso de dúvidas, acesse: https://mucrm.com.br/docs
 */

namespace {$namespace};

use MUCRM\\engine\\support\\{request, responder};
use MUCRM\\http\\handler;

class {$class} extends handler
{{$layout}
    public function __invoke(request \$req, responder \$res)
    {
        {$return}
    }
}

PHP;
    }

    /**
     * Handler de cadastro (make:handler Admin/Products --resource): listar, criar, salvar,
     * editar, atualizar e apagar, com uma página por tela.
     *
     * @param array{namespace: string, class: string, page: string} $handler
     * @param array{index: array, create: array, edit: array} $pages Saída de page() de cada tela.
     */
    public static function resource_handler_stub(array $handler, array $pages): string
    {
        $namespace = $handler['namespace'];
        $class     = $handler['class'];
        $url       = '/' . $handler['page'];
        $route     = str_replace('/', '.', $handler['page']);
        $layout    = '';
        $render    = [];

        foreach ($pages as $action => $page) {
            $data = $action === 'edit' ? "['id' => \$id]" : '[]';

            $render[$action] = $page['stack'] === stack::PHP
                ? "return \$this->view('{$page['name']}', {$data})->title('" . self::title($page['name']) . "');"
                : "return inertia('{$page['name']}', {$data});";
        }

        // Handlers do painel (admin) usam o layout do painel, quando o projeto tem um.
        if ($pages['index']['stack'] === stack::PHP && str_contains($namespace, '\\admin') && is_dir(kernel::base_path('themes/panels/admin/_layouts'))) {
            $layout = "\n    protected string \$layout = 'panels.admin._layouts.app';\n";
        }

        return <<<PHP
<?php

/**
 * Gerado pelo MUCRM Framework.
 * Em caso de dúvidas, acesse: https://mucrm.com.br/docs
 */

namespace {$namespace};

use MUCRM\\http\\handler;

class {$class} extends handler
{{$layout}
    /** GET {$url} */
    public function index()
    {
        {$render['index']}
    }

    /** GET {$url}/create */
    public function create()
    {
        {$render['create']}
    }

    /** POST {$url} */
    public function store()
    {
        // \$data = request()->check(['name' => 'required|max:255']);

        res()->success('Cadastro salvo.')->to('{$route}.index');
    }

    /** GET {$url}/{id}/edit */
    public function edit(int \$id)
    {
        {$render['edit']}
    }

    /** PUT {$url}/{id} */
    public function update(int \$id)
    {
        // \$data = request()->check(['name' => 'required|max:255']);

        res()->success('Alterações salvas.')->to('{$route}.index');
    }

    /** DELETE {$url}/{id} */
    public function destroy(int \$id)
    {
        res()->success('Cadastro apagado.')->to('{$route}.index');
    }
}

PHP;
    }

    /**
     * Rotas do handler de cadastro, prontas para colar no routes/web.php.
     *
     * @param array{class: string, page: string} $handler
     * @return list<string>
     */
    public static function resource_routes(array $handler): array
    {
        $url   = '/' . $handler['page'];
        $name  = str_replace('/', '.', $handler['page']);
        $class = $handler['class'];

        return [
            "uri::get('{$url}', [{$class}::class, 'index'])->name('{$name}.index');",
            "uri::get('{$url}/create', [{$class}::class, 'create'])->name('{$name}.create');",
            "uri::post('{$url}', [{$class}::class, 'store'])->name('{$name}.store');",
            "uri::get('{$url}/{id:number}/edit', [{$class}::class, 'edit'])->name('{$name}.edit');",
            "uri::put('{$url}/{id:number}', [{$class}::class, 'update'])->name('{$name}.update');",
            "uri::delete('{$url}/{id:number}', [{$class}::class, 'destroy'])->name('{$name}.destroy');",
        ];
    }

    /**
     * @param list<string> $dirs
     * @return array{path: string, name: string, stack: string, contents: string}
     */
    private static function php_view(array $dirs, string $base, ?string $module): array
    {
        $file = scaffolding::snake($base);
        scaffolding::assert_identifier($file, 'Nome da view');

        $path = implode('/', array_merge($dirs, [$file]));
        $dots = implode('.', array_merge($dirs, [$file]));

        // legacy: o mesmo arquivo na pasta php/ (projetos 2.3 a 2.5), que também é lida. Se ele
        // existir, nada é gerado: a view nova na raiz esconderia a que o projeto já tem.
        if ($module !== null) {
            $relative = "app/modules/{$module}/views/{$path}.mucrm.php";
            $legacy   = "app/modules/{$module}/views/php/{$path}.mucrm.php";
            $name     = "{$module}.{$dots}";
        } elseif (self::is_shared_folder($dirs)) {
            // themes/panels/admin/...: pasta compartilhada, fora dos temas (como no view::render)
            $relative = "themes/{$path}.mucrm.php";
            $legacy   = null;
            $name     = $dots;
        } else {
            $relative = 'themes/' . self::theme() . "/{$path}.mucrm.php";
            $legacy   = 'themes/' . self::theme() . "/php/{$path}.mucrm.php";
            $name     = $dots;
        }

        $title = self::title($file);

        $contents = <<<PHP
<?php // No handler: return \$this->view('{$name}', [...]); ?>

<main>
    <h1>{$title}</h1>
</main>

PHP;

        return [
            'path'     => kernel::base_path($relative),
            'name'     => $name,
            'stack'    => stack::PHP,
            'contents' => $contents,
            'legacy'   => $legacy !== null ? kernel::base_path($legacy) : null,
        ];
    }

    /**
     * @param list<string> $dirs
     * @return array{path: string, name: string, stack: string, contents: string}
     */
    private static function inertia_page(array $dirs, string $base, ?string $module, string $stack): array
    {
        $component = scaffolding::pascal($base);

        if (!preg_match('/^[A-Z][A-Za-z0-9]*$/', $component)) {
            throw new \InvalidArgumentException("Nome de componente inválido: {$base}.");
        }

        // As páginas ficam no tema da entrada JavaScript (o ativo ou, como fallback, o default).
        $entry      = stack::entry_in(view::theme_stack(), $stack);
        $theme      = $entry !== null ? explode('/', $entry[1])[1] : self::theme();
        $typescript = stack::typescript($stack, $theme);
        $file       = implode('/', array_merge($dirs, [$component])) . stack::extension($stack, $typescript);
        $page       = implode('/', array_merge($dirs, [$component]));

        if ($module !== null) {
            $relative = "app/modules/{$module}/views/{$stack}/{$file}";
            $name     = "{$module}::{$page}";
        } else {
            $relative = "themes/{$theme}/{$stack}/pages/{$file}";
            $name     = $page;
        }

        $contents = $stack === stack::VUE
            ? self::vue($name, $component, $typescript)
            : self::react($name, $component, $typescript);

        return ['path' => kernel::base_path($relative), 'name' => $name, 'stack' => $stack, 'contents' => $contents];
    }

    /**
     * Pasta de themes/ que não é tema (panels, mails, gates...), como em view::render.
     *
     * @param list<string> $dirs
     */
    private static function is_shared_folder(array $dirs): bool
    {
        if ($dirs === [] || !is_dir(kernel::base_path('themes/' . $dirs[0]))) {
            return false;
        }

        return !in_array($dirs[0], view::theme_stack(), true);
    }

    /** admin.user_profile → User profile */
    private static function title(string $name): string
    {
        $last = (string) preg_replace('/^.*[.\/:]/', '', $name);

        return ucfirst(str_replace('_', ' ', scaffolding::snake($last)));
    }

    private static function vue(string $name, string $component, bool $typescript): string
    {
        $script = $typescript ? '<script setup lang="ts">' : '<script setup>';
        $props  = $typescript ? "defineProps<{\n    // server: { name: string }\n}>()" : "defineProps({\n    // server: Object,\n})";

        return <<<VUE
{$script}
import { Head } from '@inertiajs/vue3'
import AppLayout from '@/layouts/AppLayout.vue'

// Layout em volta da página (ex.: AdminLayout nas páginas do painel).
defineOptions({ layout: AppLayout })

// Props do handler: return inertia('{$name}', ['server' => \$server]);
{$props}
</script>

<template>
    <Head title="{$component}" />

    <h1>{$component}</h1>
</template>

VUE;
    }

    private static function react(string $name, string $component, bool $typescript): string
    {
        $types     = $typescript ? "type Props = {\n    // server: { name: string }\n}\n\n" : '';
        $signature = $typescript ? 'props: Props' : 'props';

        return <<<JSX
import { Head } from '@inertiajs/react'
import AppLayout from '@/layouts/AppLayout'

{$types}// Props do handler: return inertia('{$name}', ['server' => \$server]);
export default function {$component}({$signature}) {
    return (
        <>
            <Head title="{$component}" />

            <h1>{$component}</h1>
        </>
    )
}

// Layout em volta da página (ex.: AdminLayout nas páginas do painel).
{$component}.layout = (page) => <AppLayout>{page}</AppLayout>

JSX;
    }
}
