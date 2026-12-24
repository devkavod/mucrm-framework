<?php

namespace MUCRM\engine\console;

use MUCRM\engine\core\{config, kernel};
use MUCRM\engine\support\stack;
use MUCRM\engine\template\view;

/**
 * Generator: decides where handlers, views and pages are born, and under what name.
 *
 * The stack comes from config/system.php ('stack' => 'php' | 'vue' | 'react'); the commands
 * never ask. All name conversion lives here:
 *
 *   folders            snake_case      Admin/UserProfile → admin/
 *   handler            snake_case      user_profile_handler.php
 *   view (php)         snake_case      themes/{theme}/admin/user_profile.mucrm.php
 *   page (vue/react)   PascalCase      themes/{theme}/vue/pages/admin/UserProfile.vue
 *
 * With a module, the handler goes to app/modules/{module}/handlers/, the view (php) to
 * app/modules/{module}/views/ and the page (vue/react) to app/modules/{module}/views/{stack}/.
 */
final class generator
{
    /** Loads config/ when the command runs without booting the engine. */
    public static function load_config(): void
    {
        if (config::get('system') === null) {
            config::load(kernel::base_path('config'));
        }
    }

    /** Project stack (config system.stack, or guessed from the theme). */
    public static function stack(): string
    {
        self::load_config();

        return stack::current();
    }

    /** Active theme (system.theme). */
    public static function theme(): string
    {
        self::load_config();

        return view::theme_stack()[0];
    }

    /**
     * --module=blog → 'blog' (validated snake_case); without the option, null.
     */
    public static function module(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (!preg_match('/^[A-Za-z][A-Za-z0-9_\-]*$/', trim($value))) {
            throw new \InvalidArgumentException('Invalid module name: use letters, numbers and _ (e.g. blog, hall_fame).');
        }

        $module = scaffolding::snake($value);
        scaffolding::assert_identifier($module, 'Module name');

        return $module;
    }

    /** A module's migrations folder: app/modules/{module}/migrations. */
    public static function migrations_path(string $module): string
    {
        return kernel::base_path("app/modules/{$module}/migrations");
    }

    /** @var array<string, array{0: string, 1: string}> kind => [folder in the project, namespace] */
    private const PLACES = [
        'models'        => ['app/shared/models', 'MUCRM\\shared\\models'],
        'jobs'          => ['app/shared/jobs', 'MUCRM\\shared\\jobs'],
        'events'        => ['app/shared/events', 'MUCRM\\shared\\events'],
        'data'          => ['app/http/data', 'MUCRM\\http\\data'],
        'middlewares'   => ['app/http/middlewares', 'MUCRM\\http\\middlewares'],
        'seeders'       => ['database/seeders', 'MUCRM\\database\\seeders'],
        'commands'      => ['app/console/commands', 'MUCRM\\console\\commands'],
        'mailers'       => ['app/shared/mailers', 'MUCRM\\shared\\mailers'],
        'notifications' => ['app/shared/notifications', 'MUCRM\\shared\\notifications'],
    ];

    /**
     * Where a class of a kind is born (models, jobs, events, data, middlewares, seeders, commands,
     * mailers, notifications): in the project,
     * or, with a module, in app/modules/{module}/{kind}.
     *
     * @return array{path: string, namespace: string}
     */
    public static function place(string $kind, string $class, ?string $module = null): array
    {
        [$dir, $namespace] = self::PLACES[$kind] ?? throw new \InvalidArgumentException("Unknown kind: {$kind}");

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
     *         page is the name without the suffix, with the folders (admin/Dashboard), for the view.
     */
    public static function handler(string $name, ?string $module = null): array
    {
        [$dirs, $base] = scaffolding::split_name($name, 'Handler name');

        $class = scaffolding::ensure_suffix(scaffolding::snake($base), 'handler');
        scaffolding::assert_identifier($class, 'Handler name');

        $page = preg_replace('/_handler$/', '', $class);

        if ($page === '' || $page === 'handler') {
            throw new \InvalidArgumentException('Invalid handler name: pass a name (e.g. Home).');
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
     * View (php stack) or Inertia page (vue/react).
     *
     * @return array{path: string, name: string, stack: string, contents: string, legacy?: string|null}
     *         name: what the handler passes to $this->view() or inertia().
     *         legacy: the same file in the php/ folder (projects 2.3 through 2.5); if it exists, it blocks.
     */
    public static function page(string $name, ?string $module, string $stack): array
    {
        [$dirs, $base] = scaffolding::split_name($name, 'Page name');

        foreach ($dirs as $dir) {
            scaffolding::assert_identifier($dir, 'Folder name');
        }

        return $stack === stack::PHP
            ? self::php_view($dirs, $base, $module)
            : self::inertia_page($dirs, $base, $module, $stack);
    }

    /** Handler contents. */
    public static function handler_stub(array $handler, array $page): string
    {
        $namespace = $handler['namespace'];
        $class     = $handler['class'];
        $layout    = '';

        if ($page['stack'] === stack::PHP) {
            $title  = self::title($page['name']);
            $return = "return \$this->view('{$page['name']}', [])->title('{$title}');";

            // Admin handlers use the admin layout, when the project has one.
            if (str_contains($namespace, '\\admin') && is_dir(kernel::base_path('themes/panels/admin/_layouts'))) {
                $layout = "\n    protected string \$layout = 'panels.admin._layouts.app';\n";
            }
        } else {
            $return = "return inertia('{$page['name']}', []);";
        }

        return <<<PHP
<?php

/**
 * Generated by the MUCRM Framework.
 * Questions: https://mucrm.com.br/docs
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
     * Resource handler (make:handler Admin/Products --resource): list, create, store,
     * edit, update and delete, with one page per screen.
     *
     * @param array{namespace: string, class: string, page: string} $handler
     * @param array{index: array, create: array, edit: array} $pages Output of page() for each screen.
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

        // Admin handlers use the admin layout, when the project has one.
        if ($pages['index']['stack'] === stack::PHP && str_contains($namespace, '\\admin') && is_dir(kernel::base_path('themes/panels/admin/_layouts'))) {
            $layout = "\n    protected string \$layout = 'panels.admin._layouts.app';\n";
        }

        return <<<PHP
<?php

/**
 * Generated by the MUCRM Framework.
 * Questions: https://mucrm.com.br/docs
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

        res()->success('Record saved.')->to('{$route}.index');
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

        res()->success('Changes saved.')->to('{$route}.index');
    }

    /** DELETE {$url}/{id} */
    public function destroy(int \$id)
    {
        res()->success('Record deleted.')->to('{$route}.index');
    }
}

PHP;
    }

    /**
     * Routes for the resource handler, ready to paste into routes/web.php.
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
        scaffolding::assert_identifier($file, 'View name');

        $path = implode('/', array_merge($dirs, [$file]));
        $dots = implode('.', array_merge($dirs, [$file]));

        // legacy: the same file in the php/ folder (projects 2.3 through 2.5), which is also read. If it
        // exists, nothing is generated: a new view at the root would hide the one the project already has.
        if ($module !== null) {
            $relative = "app/modules/{$module}/views/{$path}.mucrm.php";
            $legacy   = "app/modules/{$module}/views/php/{$path}.mucrm.php";
            $name     = "{$module}.{$dots}";
        } elseif (self::is_shared_folder($dirs)) {
            // themes/panels/admin/...: a shared folder, outside the themes (as in view::render)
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
<?php // In the handler: return \$this->view('{$name}', [...]); ?>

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
            throw new \InvalidArgumentException("Invalid component name: {$base}.");
        }

        // Pages live in the JavaScript entry's theme (the active one or, as a fallback, default).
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
     * A themes/ folder that is not a theme (panels, mails, gates...), as in view::render.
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
        $props  = $typescript ? "defineProps<{\n    // customer: { name: string }\n}>()" : "defineProps({\n    // server: Object,\n})";

        return <<<VUE
{$script}
import { Head } from '@inertiajs/vue3'
import AppLayout from '@/layouts/AppLayout.vue'

// Layout around the page (e.g. AdminLayout on the admin pages).
defineOptions({ layout: AppLayout })

// Handler props: return inertia('{$name}', ['customer' => \$customer]);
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
        $types     = $typescript ? "type Props = {\n    // customer: { name: string }\n}\n\n" : '';
        $signature = $typescript ? 'props: Props' : 'props';

        return <<<JSX
import { Head } from '@inertiajs/react'
import AppLayout from '@/layouts/AppLayout'

{$types}// Handler props: return inertia('{$name}', ['customer' => \$customer]);
export default function {$component}({$signature}) {
    return (
        <>
            <Head title="{$component}" />

            <h1>{$component}</h1>
        </>
    )
}

// Layout around the page (e.g. AdminLayout on the admin pages).
{$component}.layout = (page) => <AppLayout>{page}</AppLayout>

JSX;
    }
}
